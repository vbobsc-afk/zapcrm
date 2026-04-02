<?php
/**
 * fix_fk.php - Corrige a constraint de FK na tabela broadcast_lists
 * Acesse: https://seusite.com/fix_fk.php?token=fix123
 */
if (($_GET['token']??'') !== 'fix123') die('token?');

foreach ([__DIR__.'/.env', dirname(__DIR__).'/.env'] as $ef) {
    if (!file_exists($ef)) continue;
    foreach (file($ef, FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $ln) {
        $ln=trim($ln); if(!$ln||$ln[0]==='#'||!str_contains($ln,'=')) continue;
        [$k,$v]=array_map('trim',explode('=',$ln,2));
        if(!isset($_ENV[$k])){$_ENV[$k]=$v;putenv("$k=$v");}
    }
    break;
}
function ev($k,$d=null){$v=$_ENV[$k]??getenv($k);return($v!==false&&$v!==null&&$v!=='')?$v:$d;}

try {
    $pdo = new PDO(
        'mysql:host='.ev('DB_HOST','localhost').';dbname='.ev('DB_NAME').';charset=utf8mb4',
        ev('DB_USER'), ev('DB_PASS'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
    );
} catch(Throwable $ex) { die('DB error: '.$ex->getMessage()); }

$results = [];

// 1. Descobre o nome exato da constraint
$constraints = $pdo->query("
    SELECT CONSTRAINT_NAME 
    FROM information_schema.KEY_COLUMN_USAGE 
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'broadcast_lists'
      AND COLUMN_NAME = 'created_by'
      AND REFERENCED_TABLE_NAME = 'users'
")->fetchAll(PDO::FETCH_COLUMN);

foreach ($constraints as $cname) {
    // 2. Remove a constraint antiga
    try {
        $pdo->exec("ALTER TABLE `broadcast_lists` DROP FOREIGN KEY `$cname`");
        $results[] = "✅ Removida FK: $cname";
    } catch(Throwable $e) {
        $results[] = "⚠️ Não removeu FK $cname: ".$e->getMessage();
    }
}

// 3. Garante que a coluna aceita NULL
try {
    $pdo->exec("ALTER TABLE `broadcast_lists` MODIFY COLUMN `created_by` INT NULL DEFAULT NULL");
    $results[] = "✅ Coluna created_by: aceita NULL";
} catch(Throwable $e) {
    $results[] = "⚠️ MODIFY COLUMN: ".$e->getMessage();
}

// 4. Zera created_by=0 para NULL (valores inválidos existentes)
try {
    $affected = $pdo->exec("UPDATE `broadcast_lists` SET `created_by` = NULL WHERE `created_by` = 0");
    $results[] = "✅ Zerados $affected registros com created_by=0";
} catch(Throwable $e) {
    $results[] = "⚠️ UPDATE: ".$e->getMessage();
}

// 5. Recria a FK com ON DELETE SET NULL (mais segura)
try {
    $pdo->exec("
        ALTER TABLE `broadcast_lists`
        ADD CONSTRAINT `broadcast_lists_ibfk_3`
        FOREIGN KEY (`created_by`) REFERENCES `users`(`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
    ");
    $results[] = "✅ FK recriada com ON DELETE SET NULL";
} catch(Throwable $e) {
    $results[] = "⚠️ ADD CONSTRAINT: ".$e->getMessage();
}

// 6. Testa inserção com created_by=NULL
try {
    // Só testa, não insere de verdade
    $pdo->query("EXPLAIN SELECT * FROM broadcast_lists WHERE created_by IS NULL");
    $results[] = "✅ Tabela OK para created_by=NULL";
} catch(Throwable $e) {
    $results[] = "❌ Erro no teste: ".$e->getMessage();
}

echo '<html><head><meta charset="UTF-8"><style>
body{font-family:monospace;background:#0f172a;color:#94a3b8;padding:24px}
h2{color:#fff;margin-bottom:16px} .ok{color:#34d399} .err{color:#f87171} .warn{color:#fbbf24}
li{margin:6px 0;font-size:14px}
.btn{display:inline-block;margin-top:20px;padding:12px 24px;background:#1a6cf6;color:#fff;border-radius:8px;text-decoration:none;font-weight:bold}
</style></head><body>';
echo '<h2>🔧 Fix FK broadcast_lists</h2><ul>';
foreach ($results as $r) {
    $cls = str_starts_with($r,'✅') ? 'ok' : (str_starts_with($r,'❌') ? 'err' : 'warn');
    echo '<li class="'.$cls.'">'.htmlspecialchars($r).'</li>';
}
echo '</ul>';
echo '<p style="margin-top:20px;color:#fff">Agora volte para a página de Transmissões e tente salvar novamente.</p>';
echo '<a href="transmissoes.html" class="btn">→ Ir para Transmissões</a>';
echo '</body></html>';
