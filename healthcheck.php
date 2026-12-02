<?php
// Verificação de conexão com o banco (não exibe credenciais).
header('Content-Type: text/plain; charset=utf-8');
$url = getenv('DATABASE_URL') ?: '';
if ($url === '') { http_response_code(500); exit("DATABASE_URL ausente\n"); }
$p = parse_url($url);
try {
    $pdo = new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=require', $p['host'] ?? '', $p['port'] ?? 5432, ltrim($p['path'] ?? '/postgres', '/')),
        rawurldecode($p['user'] ?? ''), rawurldecode($p['pass'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);
    echo "OK: conectado ao PostgreSQL " . $pdo->query('SHOW server_version')->fetchColumn() . " em " . ($p['host'] ?? '') . "\n";
} catch (Throwable $e) {
    http_response_code(500);
    echo "ERRO: " . preg_replace('/password=[^;\s]*/i', 'password=***', $e->getMessage()) . "\n";
}
