<?php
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

header('Content-Type: text/html; charset=utf-8');

// Conecta banco
try{
    $pdo=new PDO('mysql:host='.$e('DB_HOST','localhost').';dbname='.$e('DB_NAME').';charset=utf8mb4',
        $e('DB_USER'),$e('DB_PASS'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $terminals=$pdo->query("SELECT * FROM terminals WHERE active=1")->fetchAll();
}catch(Exception $ex){die('Erro banco: '.$ex->getMessage());}

$results=[];

foreach($terminals as $t){
    $webhookUrl='https://'.$_SERVER['HTTP_HOST'].'/webhook?i='.$t['zapi_instance'];
    $base='https://api.z-api.io/instances/'.$t['zapi_instance'].'/token/'.$t['zapi_token'];
    $clientToken=$t['zapi_client_token']??'';
    
    $endpoints=[
        'Recebidas'   => '/update-webhook-received',
        'Status'      => '/update-webhook-message-status',
        'Desconectado'=> '/update-webhook-disconnected',
        'Conectado'   => '/update-webhook-connected',
    ];
    
    $res=['terminal'=>$t['name'],'instance'=>$t['zapi_instance'],'webhook_url'=>$webhookUrl,'endpoints'=>[]];
    
    foreach($endpoints as $label=>$ep){
        $payload=$label==='Status' 
            ? ['value'=>$webhookUrl]
            : ['value'=>$webhookUrl];
        
        // Z-API usa campo diferente por endpoint
        if($label==='Recebidas') $payload=['webhookReceived'=>$webhookUrl];
        elseif($label==='Status') $payload=['webhookMessageStatus'=>$webhookUrl];
        elseif($label==='Desconectado') $payload=['webhookDisconnected'=>$webhookUrl];
        elseif($label==='Conectado') $payload=['webhookConnected'=>$webhookUrl];
        
        $ch=curl_init($base.$ep);
        curl_setopt_array($ch,[
            CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
            CURLOPT_POSTFIELDS=>json_encode($payload),
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Client-Token: '.$clientToken],
            CURLOPT_TIMEOUT=>10,CURLOPT_SSL_VERIFYPEER=>false,
        ]);
        $resp=curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        $ok=$code>=200&&$code<300;
        $res['endpoints'][$label]=['ok'=>$ok,'code'=>$code,'resp'=>substr($resp,0,100)];
    }
    
    // Verifica status de conexão
    $ch=curl_init($base.'/status');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_SSL_VERIFYPEER=>false,
        CURLOPT_HTTPHEADER=>['Client-Token: '.$clientToken]]);
    $sr=json_decode(curl_exec($ch),true)??[];curl_close($ch);
    $res['connected']=($sr['connected']??false)||($sr['status']??'')==='CONNECTED';
    $res['status_raw']=$sr;
    
    $results[]=$res;
}

// Cria diretório de logs se não existe
@mkdir(__DIR__.'/storage/logs',0755,true);
@touch(__DIR__.'/storage/logs/webhook_debug.log');

?><!DOCTYPE html>
<html lang="pt-BR"><head><meta charset="UTF-8"><title>Setup Webhook</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Segoe UI',sans-serif;background:#0f172a;color:#e2e8f0;padding:20px;font-size:13px}
h1{color:#7dd3fc;font-size:18px;margin-bottom:16px}
.card{background:#1e293b;border-radius:10px;padding:16px;margin-bottom:12px}
.ok{color:#4ade80;font-weight:700}.err{color:#f87171;font-weight:700}.warn{color:#fbbf24;font-weight:700}
.row{display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px solid #0f172a;font-size:13px}
.row:last-child{border:none}
code{background:#0f172a;padding:3px 8px;border-radius:4px;font-size:12px;color:#7dd3fc;word-break:break-all}
.btn{display:inline-block;padding:10px 22px;border-radius:8px;font-weight:700;font-size:13px;text-decoration:none;font-family:sans-serif;color:#fff;background:#1a6cf6;margin-top:10px}
</style></head><body>
<h1>🔗 Setup Webhook — ZapCRM</h1>

<?php foreach($results as $res): ?>
<div class="card">
    <div class="row"><span><b><?=htmlspecialchars($res['terminal'])?></b></span>
        <span class="<?=$res['connected']?'ok':'err'?>"><?=$res['connected']?'✅ Conectado':'❌ Desconectado'?></span>
    </div>
    <div class="row"><span>Instance</span><span><code><?=$res['instance']?></code></span></div>
    <div class="row"><span>URL do Webhook</span><span><code><?=$res['webhook_url']?></code></span></div>
    
    <div style="margin-top:10px">
    <?php foreach($res['endpoints'] as $label=>$ep): ?>
    <div class="row">
        <span><?=$label?></span>
        <span class="<?=$ep['ok']?'ok':'err'?>"><?=$ep['ok']?'✅ '.$ep['code']:'❌ '.$ep['code'].' — '.$ep['resp']?></span>
    </div>
    <?php endforeach; ?>
    </div>
</div>
<?php endforeach; ?>

<div class="card">
    <div class="row"><span>Diretório de logs</span>
        <span class="<?=is_writable(__DIR__.'/storage/logs')?'ok':'err'?>">
            <?=is_writable(__DIR__.'/storage/logs')?'✅ Gravável':'❌ Sem permissão'?>
        </span>
    </div>
    <div class="row"><span>Log file</span>
        <span class="<?=file_exists(__DIR__.'/storage/logs/webhook_debug.log')?'ok':'warn'?>">
            <?=file_exists(__DIR__.'/storage/logs/webhook_debug.log')?'✅ Criado':'⚠️ Não existe ainda'?>
        </span>
    </div>
</div>

<div class="card" style="background:#064e3b;border:1px solid #059669">
<p class="ok">✅ Webhooks configurados! Agora teste:</p>
<ol style="margin:10px 0 0 18px;line-height:2">
    <li>Envie uma mensagem do WhatsApp para o número do terminal</li>
    <li>Acesse <a href="/check_webhook.php" style="color:#7dd3fc">/check_webhook.php</a> para ver o log</li>
    <li>A mensagem deve aparecer no <a href="/" style="color:#7dd3fc">ZapCRM</a></li>
</ol>
</div>

<p style="color:#334155;font-size:11px;margin-top:10px">Delete este arquivo após usar.</p>
</body></html>
