<?php
/**
 * Migration: Novos campos de configuracao IA na tabela ai_guidelines
 * Execute UMA VEZ: php migrate_ia_config.php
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

$adds = [
    'ia_assume_automatico'  => "TINYINT(1) NOT NULL DEFAULT 1",
    'ia_retoma_inatividade' => "TINYINT(1) NOT NULL DEFAULT 0",
    'ia_minutos_retomar'    => "INT NOT NULL DEFAULT 15",
    'ia_fora_horario'       => "TINYINT(1) NOT NULL DEFAULT 1",
    'msg_fora_horario'      => "TEXT NULL",
    'ia_max_mensagens'      => "INT NOT NULL DEFAULT 10",
    'transferir_intencoes'  => "TEXT NULL COMMENT 'JSON array de intencoes'",
];

foreach ($adds as $col => $def) {
    if (!in_array($col, $cols)) {
        $pdo->exec("ALTER TABLE ai_guidelines ADD COLUMN `$col` $def");
        echo "  + $col\n";
    } else {
        echo "  = $col (ja existe)\n";
    }
}

echo "\nMigration concluida!\n";
