<?php
/**
 * Migration: Adiciona coluna claude_model na tabela ai_guidelines
 * Execute UMA VEZ: php migrate_claude_model.php
 */
date_default_timezone_set('America/Sao_Paulo');

foreach ([__DIR__.'/.env', dirname(__DIR__).'/.env'] as $ef) {
    if (!file_exists($ef)) continue;
    foreach (file($ef, FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $ln) {
        $ln = trim($ln);
        if (!$ln || $ln[0]==='#' || !str_contains($ln,'=')) continue;
        [$k,$v] = array_map('trim', explode('=', $ln, 2));
        if (!isset($_ENV[$k])) { $_ENV[$k]=$v; putenv("$k=$v"); }
    }
    break;
}
$e = fn($k,$d=null) => ($_ENV[$k] ?? getenv($k)) ?: $d;

$pdo = new PDO(
    'mysql:host='.$e('DB_HOST','localhost').';dbname='.$e('DB_NAME').';charset=utf8mb4',
    $e('DB_USER'), $e('DB_PASS'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$cols = array_column($pdo->query("SHOW COLUMNS FROM ai_guidelines")->fetchAll(PDO::FETCH_ASSOC), 'Field');

if (!in_array('claude_model', $cols)) {
    $pdo->exec("ALTER TABLE ai_guidelines ADD COLUMN `claude_model` VARCHAR(80) NOT NULL DEFAULT 'claude-sonnet-4-20250514' AFTER `company_id`");
    echo "  + claude_model\n";
} else {
    echo "  = claude_model (ja existe)\n";
}

echo "\nMigration concluida!\n";
