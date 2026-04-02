<?php
/**
 * ZapCRM - migrate_whatsapp.php
 * Adiciona colunas de verificacao WhatsApp na tabela leads.
 * Acesse no navegador para executar, depois DELETE este arquivo.
 */
$envFile = __DIR__ . '/.env';
if (file_exists($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if (!$line || $line[0] === '#' || strpos($line,'=')===false) continue;
        [$k,$v] = array_map('trim', explode('=', $line, 2));
        $_ENV[$k] = $v; putenv("$k=$v");
    }
}
$e = fn($k,$d='') => $_ENV[$k] ?? getenv($k) ?: $d;

try {
    $pdo = new PDO(
        'mysql:host='.$e('DB_HOST','localhost').';dbname='.$e('DB_NAME').';charset=utf8mb4',
        $e('DB_USER'), $e('DB_PASS'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (Exception $ex) {
    die('Erro DB: '.$ex->getMessage());
}

$migrations = [
    "ALTER TABLE leads ADD COLUMN whatsapp_verified TINYINT(1) DEFAULT NULL AFTER status",
    "ALTER TABLE leads ADD COLUMN whatsapp_checked_at DATETIME DEFAULT NULL AFTER whatsapp_verified",
    "ALTER TABLE leads ADD COLUMN whatsapp_jid VARCHAR(100) DEFAULT NULL AFTER whatsapp_checked_at",
];

echo "<h2>ZapCRM - Migration WhatsApp</h2><pre>\n";
foreach ($migrations as $sql) {
    try {
        $pdo->exec($sql);
        echo "OK: $sql\n";
    } catch (PDOException $ex) {
        if (str_contains($ex->getMessage(), 'Duplicate column')) {
            echo "SKIP (ja existe): $sql\n";
        } else {
            echo "ERRO: {$ex->getMessage()} | $sql\n";
        }
    }
}
echo "\nMigration concluida! DELETE este arquivo.\n</pre>";
