<?php
/**
 * migrate_inactivity.php
 * Adiciona colunas necessárias para encerramento por inatividade.
 * Execute UMA VEZ: php migrate_inactivity.php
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
    // Colunas na conversations para registrar motivo do fechamento
    "ALTER TABLE conversations ADD COLUMN IF NOT EXISTS closed_at DATETIME NULL DEFAULT NULL",
    "ALTER TABLE conversations ADD COLUMN IF NOT EXISTS closed_by VARCHAR(50) NULL DEFAULT NULL COMMENT 'user_id, system, ai'",
    "ALTER TABLE conversations ADD COLUMN IF NOT EXISTS close_reason VARCHAR(50) NULL DEFAULT NULL COMMENT 'inactivity, resolved, manual'",

    // Campo na ai_guidelines para mensagem customizada de inatividade
    "ALTER TABLE ai_guidelines ADD COLUMN IF NOT EXISTS inactivity_message TEXT NULL DEFAULT NULL COMMENT 'Mensagem de encerramento por inatividade. Use {nome} e {protocolo}'",
    "ALTER TABLE ai_guidelines ADD COLUMN IF NOT EXISTS inactivity_minutes INT NULL DEFAULT 10 COMMENT 'Minutos de inatividade para encerrar'",
];

foreach($queries as $q){
    try {
        $pdo->exec($q);
        echo "✅ $q\n";
    } catch(Throwable $ex) {
        // Coluna já existe ou outro erro não-crítico
        echo "⚠️  ".substr($q,0,80)."... → ".$ex->getMessage()."\n";
    }
}

echo "\n✅ Migração concluída!\n";
echo "Agora configure o cron job para rodar cron_close_inactive.php a cada 2 minutos.\n";
