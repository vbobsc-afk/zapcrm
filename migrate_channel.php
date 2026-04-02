<?php
/**
 * migrate_channel.php
 * Adiciona coluna 'channel' na tabela conversations.
 * Execute UMA VEZ: php migrate_channel.php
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
    "ALTER TABLE conversations ADD COLUMN IF NOT EXISTS channel VARCHAR(20) NOT NULL DEFAULT 'whatsapp' COMMENT 'whatsapp, email, both'",
];

foreach($queries as $q){
    try {
        $pdo->exec($q);
        echo "OK $q\n";
    } catch(Throwable $ex) {
        echo "SKIP (" . $ex->getMessage() . "): $q\n";
    }
}

echo "\nMigration concluida!\n";
