<?php
/**
 * Migration: Adiciona campos de reabertura na tabela conversations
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

try {
    $pdo = new PDO(
        'mysql:host='.$e('DB_HOST','localhost').';dbname='.$e('DB_NAME').';charset=utf8mb4',
        $e('DB_USER'), $e('DB_PASS'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $cols = array_column($pdo->query("SHOW COLUMNS FROM conversations")->fetchAll(PDO::FETCH_ASSOC), 'Field');

    if (!in_array('reaberto_em', $cols)) {
        $pdo->exec("ALTER TABLE conversations ADD COLUMN reaberto_em DATETIME NULL");
        echo "✅ Coluna 'reaberto_em' adicionada\n";
    } else {
        echo "⏭ Coluna 'reaberto_em' já existe\n";
    }

    if (!in_array('motivo_reabertura', $cols)) {
        $pdo->exec("ALTER TABLE conversations ADD COLUMN motivo_reabertura VARCHAR(100) NULL");
        echo "✅ Coluna 'motivo_reabertura' adicionada\n";
    } else {
        echo "⏭ Coluna 'motivo_reabertura' já existe\n";
    }

    echo "\n🎉 Migration concluída!\n";

} catch (Throwable $ex) {
    echo "❌ Erro: " . $ex->getMessage() . "\n";
    exit(1);
}
