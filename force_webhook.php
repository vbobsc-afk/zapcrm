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
header('Content-Type: text/html; charset=utf-8');

$pdo=new PDO('mysql:host='.$e('DB_HOST','localhost').';dbname='.$e('DB_NAME').';charset=utf8mb4',
    $e('DB_USER'),$e('DB_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$t=$pdo->query("SELECT * FROM terminals WHERE active=1 LIMIT 1")->fetch();

$inst=$t['zapi_instance'];
$tok=$t['zapi_token'];
$ctok=$t['zapi_client_token']??'';
$base="https://api.z-api.io/instances/$inst/token/$tok";
$webhookUrl='https://'.$_SERVER['HTTP_HOST'].'/webhook?i='.$inst;

$log=[];

// Testa TODOS os endpoints possíveis do Z-API
$attempts=[
    // Formato novo Z-API (documentação 2024)
    ['POST','/update-webhook-received',       ['webhookReceived'=>$webhookUrl]],
    ['POST','/update-webhook-message-status', ['webhookMessageStatus'=>$webhookUrl]],
    // Formato alternativo
    ['POST','/webhook/received',              ['url'=>$webhookUrl]],
    ['POST','/webhook',                       ['received'=>$webhookUrl,'enabled'=>true]],
    // GET para ver config atual
    ['GET', '/webhook',                       []],
    ['GET', '/webhooks',                      []],
    ['GET', '/configs',                       []],
    ['GET', '/config',                        []],
];

foreach($attempts as [$method,$ep,$body]){
    $url=$base.$ep;
    $ch=curl_init($url);
    $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_SSL_VERIFYPEER=>false,
           CURLOPT_HTTPHEADER=>['Content-Type: application/json','Client-Token: '.$ctok]];
    if($method==='POST'){$opts[CURLOPT_POST]=true;$opts[CURLOPT_POSTFIELDS]=json_encode($body);}
    elseif($method==='PUT'){$opts[CURLOPT_CUSTOMREQUEST]='PUT';$opts[CURLOPT_POSTFIELDS]=json_encode($body);}
    curl_setopt_array($ch,$opts);
    $resp=curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    $log[]=[$method,$ep,$code,substr($resp,0,400)];
}

// Simulação: dispara o webhook manualmente com uma msg de teste
if(isset($_GET['simulate'])){
    $payload=json_encode([
        'phone'=>'5511973104193',
        'from'=>'5511973104193',
        'fromMe'=>false,
        'type'=>'ReceivedCallback',
        'instanceId'=>$inst,
        'messageId'=>'TEST_'.time(),
        'momment'=>time(),
        'status'=>'RECEIVED',
        'senderName'=>'Teste Manual',
        'senderPhoto'=>null,
        'broadcast'=>false,
        'text'=>['message'=>'Teste manual via simulação - '.date('H:i:s')],
        'timestamp'=>time(),
    ]);
    $ch=curl_init('https://'.$_SERVER['HTTP_HOST'].'/webhook?i='.$inst);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
        CURLOPT_POSTFIELDS=>$payload,CURLOPT_TIMEOUT=>10,CURLOPT_SSL_VERIFYPEER=>false,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json']]);
    $simResp=curl_exec($ch);$simCode=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
}

?><!DOCTYPE html><html><head><meta charset="UTF-8"><title>Force Webhook</title>
<style>
body{font-family:monospace;background:#0f172a;color:#e2e8f0;padding:20px;font-size:12px}
h2{color:#7dd3fc;margin-bottom:16px;font-size:16px}
.card{background:#1e293b;border-radius:8px;padding:14px;margin-bottom:10px}
.ok{color:#4ade80;font-weight:700}.err{color:#f87171;font-weight:700}.warn{color:#fbbf24}
pre{background:#0f172a;padding:8px;border-radius:4px;white-space:pre-wrap;color:#94a3b8;margin-top:6px}
.btn{display:inline-block;padding:10px 22px;border-radius:6px;font-weight:700;text-decoration:none;color:#fff;margin-right:8px;font-family:sans-serif;font-size:13px}
.btn-b{background:#1a6cf6}.btn-g{background:#059669}.btn-r{background:#dc2626}
table{width:100%;border-collapse:collapse}
td,th{padding:6px 10px;text-align:left;border-bottom:1px solid #0f172a;font-size:12px}
th{color:#94a3b8;font-weight:600}
</style></head><body>
<h2>🔗 Force Webhook — ZapCRM</h2>

<div class="card">
<p><b>Terminal:</b> <?=htmlspecialchars($t['name'])?></p>
<p><b>Instance:</b> <?=$inst?></p>
<p><b>Webhook URL:</b> <span style="color:#4ade80"><?=$webhookUrl?></span></p>
</div>

<div class="card">
<table>
<tr><th>Método</th><th>Endpoint</th><th>HTTP</th><th>Resposta</th></tr>
<?php foreach($log as [$m,$ep,$code,$resp]):
    $ok=$code>=200&&$code<300;
    $j=json_decode($resp,true);
    $rShow=$j?json_encode($j,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT):$resp;
?>
<tr>
    <td><b><?=$m?></b></td>
    <td><?=$ep?></td>
    <td class="<?=$ok?'ok':'err'?>"><?=$code?></td>
    <td><pre><?=htmlspecialchars(substr($rShow,0,200))?></pre></td>
</tr>
<?php endforeach; ?>
</table>
</div>

<?php if(isset($_GET['simulate'])): ?>
<div class="card" style="border:1px solid <?=$simCode===200?'#059669':'#dc2626'?>">
<p class="<?=$simCode===200?'ok':'err'?>">Simulação HTTP <?=$simCode?>: <?=htmlspecialchars($simResp)?></p>
<?php if($simCode===200): ?>
<p style="margin-top:8px;color:#4ade80">✅ Webhook funcionando! Veja no <a href="/" style="color:#7dd3fc">ZapCRM</a></p>
<?php endif; ?>
</div>
<?php endif; ?>

<div class="card">
<p style="margin-bottom:12px;color:#94a3b8">Ações:</p>
<a href="?simulate=1" class="btn btn-g">🧪 Simular mensagem recebida agora</a>
<a href="/check_webhook.php" class="btn btn-b">📋 Ver log do webhook</a>
<a href="/" class="btn" style="background:#475569">🏠 ZapCRM</a>
</div>

<div class="card" style="background:#1e3a5f;border:1px solid #3b82f6">
<p style="color:#7dd3fc;font-weight:700;margin-bottom:10px">📋 Configuração MANUAL no Z-API (necessária):</p>
<ol style="margin-left:18px;line-height:2.4;color:#cbd5e1">
    <li>Acesse <a href="https://app.z-api.io" target="_blank" style="color:#7dd3fc"><b>app.z-api.io</b></a></li>
    <li>Selecione a instância <b style="color:#fbbf24"><?=$inst?></b></li>
    <li>Menu lateral → <b>Webhooks</b></li>
    <li>Campo <b>"Ao receber"</b> → cole o URL abaixo e salve:</li>
</ol>
<div style="background:#0f172a;padding:10px;border-radius:6px;margin-top:8px;word-break:break-all">
    <span style="color:#4ade80;font-size:13px"><?=$webhookUrl?></span>
</div>
</div>

</body></html>
