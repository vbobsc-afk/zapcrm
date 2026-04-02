<?php
foreach([__DIR__.'/.env'] as $ef){
    if(!file_exists($ef))continue;
    foreach(file($ef,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $ln){
        $ln=trim($ln);if(!$ln||$ln[0]==='#')continue;
        $pos=strpos($ln,'=');if($pos===false)continue;
        $_ENV[trim(substr($ln,0,$pos))]=trim(substr($ln,$pos+1));
    }
}
$e=fn($k,$d='')=>$_ENV[$k]??$d;
$pdo=new PDO('mysql:host='.$e('DB_HOST','localhost').';dbname='.$e('DB_NAME').';charset=utf8mb4',$e('DB_USER'),$e('DB_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);

// Mostra colunas da tabela orders
$cols=$pdo->query("DESCRIBE orders")->fetchAll(PDO::FETCH_ASSOC);
echo "COLUNAS DA TABELA ORDERS:\n";
foreach($cols as $c) echo "  {$c['Field']} ({$c['Type']}) ".($c['Null']==='YES'?'NULL':'NOT NULL')."\n";

// Últimos pedidos
echo "\nÚLTIMOS 5 PEDIDOS:\n";
$ords=$pdo->query("SELECT id,order_number,customer_name,status,total_amount,created_at FROM orders ORDER BY id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
foreach($ords as $o) echo "  #{$o['id']} {$o['order_number']} | {$o['customer_name']} | {$o['status']} | R${$o['total_amount']} | {$o['created_at']}\n";
echo count($ords)==0?"  Nenhum pedido encontrado\n":"";
