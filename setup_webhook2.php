<?php
// Testa todos os endpoints possíveis do Z-API para webhook
foreach([__DIR__.'/.env'] as $ef){
    if(!file_exists($ef))continue;
    foreach(file($ef,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $ln){
        $ln=trim($ln);if(!$ln||$ln[0]==='#')continue;
        $pos=strpos($ln,'=');if($pos===false)continue;
        $_ENV[trim(substr($ln,0,$pos))]=trim(substr($ln,$pos+1));
    }
}
$e=fn($k,$d='')=>$_ENV[$k]??$d;
header('Content-Type: text/html; charset=utf-8');

try{
    $pdo=new PDO('mysql:host='.$e('DB_HOST','localhost').';dbname='.$e('DB_NAME').';charset=utf8mb4',
        $e('DB_USER'),$e('DB_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $t=$pdo->query("SELECT * FROM terminals WHERE active=1 LIMIT 1")->fetch();
}catch(Exception $ex){die('Erro: '.$ex->getMessage());}

$inst=$t['zapi_instance'];
$tok=$t['zapi_token'];
$ctok=$t['zapi_client_token']??'';
$base="https://api.z-api.io/instances/$inst/token/$tok";
$webhookUrl='https://'.$_SERVER['HTTP_HOST'].'/webhook?i='.$inst;

// Testa GET nos endpoints de webhook para ver a estrutura atual
$results=[];
$getEndpoints=['/webhook','/webhooks','/get-webhook','/get-webhooks'];
foreach($getEndpoints as $ep){
    $ch=curl_init($base.$ep);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_SSL_VERIFYPEER=>false,
        CURLOPT_HTTPHEADER=>['Client-Token: '.$ctok]]);
    $resp=curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    $results['GET '.$ep]=['code'=>$code,'resp'=>substr($resp,0,300)];
}

// Tenta diferentes formatos de PUT/PATCH
$putEndpoints=[
    ['PUT','/webhook',['webhookReceived'=>$webhookUrl]],
    ['PUT','/webhook',['url'=>$webhookUrl,'enabled'=>true]],
    ['PATCH','/webhook',['webhookReceived'=>$webhookUrl]],
    ['PUT','/update-webhook',['webhookReceived'=>$webhookUrl]],
];
foreach($putEndpoints as [$method,$ep,$body]){
    $ch=curl_init($base.$ep);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_SSL_VERIFYPEER=>false,
        CURLOPT_CUSTOMREQUEST=>$method,
        CURLOPT_POSTFIELDS=>json_encode($body),
        CURLOPT_HTTPHEADER=>['Content-Type: application/json','Client-Token: '.$ctok]]);
    $resp=curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    $results["$method $ep"]=['code'=>$code,'resp'=>substr($resp,0,300)];
}

?><!DOCTYPE html><html><head><meta charset="UTF-8"><title>Webhook Test</title>
<style>body{font-family:monospace;background:#0f172a;color:#e2e8f0;padding:20px}
.ok{color:#4ade80}.err{color:#f87171}.warn{color:#fbbf24}
.card{background:#1e293b;border-radius:8px;padding:16px;margin-bottom:10px}
pre{background:#0f172a;padding:8px;border-radius:4px;white-space:pre-wrap;font-size:11px;color:#7dd3fc}</style></head>
<body>
<h2 style="color:#7dd3fc;margin-bottom:16px">🔍 Z-API Webhook Endpoints Test</h2>

<div class="card">
<p style="margin-bottom:8px"><b>Terminal:</b> <?=$t['name']?> | Instance: <?=$inst?></p>
<p><b>Webhook URL:</b> <span style="color:#7dd3fc"><?=$webhookUrl?></span></p>
</div>

<?php foreach($results as $label=>$r): 
    $ok=$r['code']>=200&&$r['code']<300;
    $j=json_decode($r['resp'],true);
?>
<div class="card">
<div style="display:flex;justify-content:space-between;margin-bottom:6px">
    <b><?=$label?></b>
    <span class="<?=$ok?'ok':'err'?>">HTTP <?=$r['code']?></span>
</div>
<pre><?=htmlspecialchars(json_encode($j,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)??$r['resp'])?></pre>
</div>
<?php endforeach; ?>

<div class="card" style="background:#1e3a5f;border:1px solid #3b82f6">
<h3 style="color:#7dd3fc;margin-bottom:12px">📋 Configuração Manual no Z-API</h3>
<p style="margin-bottom:8px">Acesse: <a href="https://app.z-api.io" target="_blank" style="color:#7dd3fc">https://app.z-api.io</a></p>
<ol style="margin-left:18px;line-height:2.2">
    <li>Clique na instância <b><?=$inst?></b></li>
    <li>Vá em <b>Webhooks</b> ou <b>Configurações</b></li>
    <li>Em <b>"Ao receber"</b> coloque:<br>
        <code style="background:#0f172a;padding:4px 8px;border-radius:4px;color:#4ade80;display:inline-block;margin-top:4px"><?=$webhookUrl?></code>
    </li>
    <li>Clique em <b>Salvar</b></li>
</ol>
</div>

</body></html>
