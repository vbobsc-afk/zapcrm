<?php
// Lê o log do webhook e mostra o problema
$log = __DIR__.'/storage/logs/webhook_debug.log';
header('Content-Type: text/plain; charset=utf-8');

if(!file_exists($log)){
    echo "Log não existe: $log\n";
    echo "Isso significa que o webhook NÃO está sendo chamado!\n";
    echo "\nVerifique a URL do webhook no Z-API:\n";
    
    // Carrega .env
    foreach([__DIR__.'/.env'] as $ef){
        if(!file_exists($ef))continue;
        foreach(file($ef,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $ln){
            $ln=trim($ln);if(!$ln||$ln[0]==='#')continue;
            $pos=strpos($ln,'=');if($pos===false)continue;
            $_ENV[trim(substr($ln,0,$pos))]=trim(substr($ln,$pos+1));
        }
    }
    $e=fn($k,$d='')=>$_ENV[$k]??$d;
    echo "URL correta: https://".$_SERVER['HTTP_HOST']."/webhook?i=";
    
    // Busca instance do terminal
    try{
        $pdo=new PDO('mysql:host='.$e('DB_HOST','localhost').';dbname='.$e('DB_NAME').';charset=utf8mb4',$e('DB_USER'),$e('DB_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $t=$pdo->query("SELECT zapi_instance,zapi_token FROM terminals WHERE active=1 LIMIT 1")->fetch();
        if($t){
            echo $t['zapi_instance']."\n";
            echo "\nInstance: ".$t['zapi_instance']."\n";
            echo "Token: ".$t['zapi_token']."\n";
        }
    }catch(Exception $ex){echo "Erro banco: ".$ex->getMessage();}
    exit;
}

// Mostra últimas linhas do log
$lines = file($log);
$total = count($lines);
echo "Total de linhas no log: $total\n";
echo "Últimas 30 entradas:\n";
echo "=".str_repeat("=",60)."\n";
$last = array_slice($lines, -30);
foreach($last as $l) echo $l;
echo "\n=".str_repeat("=",60)."\n";

// Verifica se há erros
$errors = array_filter($lines, fn($l)=>str_contains($l,'error')||str_contains($l,'Error')||str_contains($l,'false'));
if($errors){
    echo "\nLINHAS COM ERRO:\n";
    foreach(array_slice($errors,-10) as $l) echo $l;
}
