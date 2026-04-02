<?php
// Testa a API de mensagens diretamente
foreach([__DIR__.'/.env'] as $ef){
    if(!file_exists($ef))continue;
    foreach(file($ef,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $ln){
        $ln=trim($ln);if(!$ln||$ln[0]==='#')continue;
        $pos=strpos($ln,'=');if($pos===false)continue;
        $_ENV[trim(substr($ln,0,$pos))]=trim(substr($ln,$pos+1));
    }
}
$e=fn($k,$d='')=>$_ENV[$k]??$d;

header('Content-Type: application/json');

try{
    $pdo=new PDO("mysql:host={$e('DB_HOST','localhost')};dbname={$e('DB_NAME')};charset=utf8mb4",
        $e('DB_USER'),$e('DB_PASS'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);

    // Pega a primeira conversa
    $conv=$pdo->query("SELECT id,company_id,status,mode FROM conversations ORDER BY id DESC LIMIT 1")->fetch();
    
    // Pega msgs desta conversa
    $msgs=[];
    if($conv){
        $st=$pdo->prepare("SELECT id,origin,type,content_text,content,created_at FROM messages WHERE conversation_id=? ORDER BY created_at ASC LIMIT 20");
        $st->execute([$conv['id']]);
        $msgs=$st->fetchAll();
    }

    echo json_encode([
        'conv'=>$conv,
        'total_msgs'=>count($msgs),
        'msgs'=>$msgs,
        // Testa a rota da API
        'api_test'=>null
    ],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);

}catch(Exception $e){
    echo json_encode(['error'=>$e->getMessage()]);
}
