<?php
/**
 * migrate_intent.php
 * Adiciona colunas de deteccao de intencao nas tabelas messages e conversations.
 * Execute UMA VEZ: php migrate_intent.php
 */
foreach([__DIR__.'/.env', dirname(__DIR__).'/.env'] as $ef){
    if(!file_exists($ef)) continue;
    foreach(file($ef, FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $ln){
        $ln=trim($ln); if(!$ln||$ln[0]==='#') continue;
        $pos=strpos($ln,'='); if($pos===false) continue;
        $_ENV[trim(substr($ln,0,$pos))]=trim(substr($ln,$pos+1));
    }
    break;
}
$e=fn($k,$d=null)=>$_ENV[$k]??getenv($k)?:$d;

$pdo = new PDO(
    'mysql:host='.$e('DB_HOST','localhost').';dbname='.$e('DB_NAME').';charset=utf8mb4',
    $e('DB_USER'), $e('DB_PASS'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
);

$queries = [
    // Colunas de intencao na tabela messages
    "ALTER TABLE messages ADD COLUMN IF NOT EXISTS intent VARCHAR(30) NULL DEFAULT NULL COMMENT 'interested|neutral|not_interested|asked_info|scheduled|complaint|other'",
    "ALTER TABLE messages ADD COLUMN IF NOT EXISTS intent_score DECIMAL(4,2) NULL DEFAULT NULL COMMENT 'Score de -1.0 a 1.0'",

    // Index para buscar por intencao
    "CREATE INDEX IF NOT EXISTS idx_messages_intent ON messages(intent)",
];

foreach($queries as $q){
    try {
        $pdo->exec($q);
        echo "OK $q\n";
    } catch(Throwable $ex) {
        echo "SKIP (" . $ex->getMessage() . "): $q\n";
    }
}

echo "\nMigration de intencao concluida!\n";
