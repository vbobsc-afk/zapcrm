<?php
/**
 * migrate_limites.php
 * Adiciona colunas de limites de envio em massa na tabela terminals
 * e cria tabela de log de envios em massa.
 * Execute UMA VEZ: php migrate_limites.php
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
    // Limites na tabela terminals
    "ALTER TABLE terminals ADD COLUMN IF NOT EXISTS limite_massa_por_envio INT NOT NULL DEFAULT 40 COMMENT 'Max contatos por disparo unico'",
    "ALTER TABLE terminals ADD COLUMN IF NOT EXISTS limite_massa_por_dia INT NOT NULL DEFAULT 40 COMMENT 'Max disparos em massa por dia'",
    "ALTER TABLE terminals ADD COLUMN IF NOT EXISTS intervalo_segundos INT NOT NULL DEFAULT 3 COMMENT 'Intervalo entre cada envio (anti-spam)'",

    // Tabela de log de envios em massa
    "CREATE TABLE IF NOT EXISTS envios_massa_log (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        company_id INT UNSIGNED NOT NULL,
        terminal_id INT UNSIGNED NOT NULL,
        operador_id INT UNSIGNED NOT NULL,
        quantidade INT NOT NULL DEFAULT 0,
        data_envio DATE NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_eml_terminal_data (terminal_id, data_envio),
        INDEX idx_eml_company (company_id, data_envio)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
];

foreach($queries as $q){
    try {
        $pdo->exec($q);
        echo "OK " . substr($q, 0, 80) . "...\n";
    } catch(Throwable $ex) {
        echo "SKIP (" . $ex->getMessage() . "): " . substr($q, 0, 60) . "...\n";
    }
}

echo "\nMigration de limites concluida!\n";
