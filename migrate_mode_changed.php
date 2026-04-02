<?php
/**
 * Migration: Adiciona mode_changed_at na tabela conversations
 * Registra quando o modo (ai/human) foi alterado pela última vez.
 * Usado para contar mensagens da IA apenas desde o último reset.
 */

date_default_timezone_set('America/Sao_Paulo');

// Carrega .env
$envFile = __DIR__ . '/.env';
if (file_exists($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        putenv($line);
    }
}

$e = fn($k, $d = '') => getenv($k) ?: $d;

try {
    $pdo = new PDO(
        'mysql:host=' . $e('DB_HOST', 'localhost') . ';dbname=' . $e('DB_NAME') . ';charset=utf8mb4',
        $e('DB_USER'), $e('DB_PASS'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    // Verifica se coluna já existe
    $cols = $pdo->query("SHOW COLUMNS FROM conversations LIKE 'mode_changed_at'")->fetchAll();
    if (count($cols) === 0) {
        $pdo->exec("ALTER TABLE conversations ADD COLUMN mode_changed_at DATETIME NULL DEFAULT NULL AFTER mode");
        // Inicializa com created_at para conversas existentes
        $pdo->exec("UPDATE conversations SET mode_changed_at = COALESCE(updated_at, created_at) WHERE mode_changed_at IS NULL");
        echo "OK: coluna mode_changed_at adicionada e inicializada.\n";
    } else {
        echo "OK: coluna mode_changed_at já existe.\n";
    }
} catch (Throwable $ex) {
    echo "ERRO: " . $ex->getMessage() . "\n";
    exit(1);
}
