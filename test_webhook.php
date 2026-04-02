<?php
// Simula uma mensagem do Z-API e mostra o resultado completo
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

// Conta msgs antes
$beforeCount=$pdo->query("SELECT COUNT(*) FROM messages WHERE origin='contact'")->fetchColumn();

// Payload exato que o Z-API envia
$payload=[
    'phone'=>'5511973104193',
    'fromMe'=>false,
    'momment'=>time(),
    'status'=>'RECEIVED',
    'chatName'=>'Bob Teste',
    'senderName'=>'Bob Teste',
    'senderPhoto'=>null,
    'isGroup'=>false,
    'instanceId'=>$inst,
    'messageId'=>'TEST_'.uniqid(),
    'text'=>['message'=>'Teste webhook direto '.date('H:i:s')],
];

$webhookUrl='https://'.$_SERVER['HTTP_HOST'].'/webhook?i='.$inst;

$ch=curl_init($webhookUrl);
curl_setopt_array($ch,[
    CURLOPT_RETURNTRANSFER=>true,
    CURLOPT_POST=>true,
    CURLOPT_POSTFIELDS=>json_encode($payload),
    CURLOPT_HTTPHEADER=>['Content-Type: application/json'],
    CURLOPT_TIMEOUT=>15,
    CURLOPT_SSL_VERIFYPEER=>false,
]);
$resp=curl_exec($ch);
$code=curl_getinfo($ch,CURLINFO_HTTP_CODE);
$err=curl_error($ch);
curl_close($ch);

// Conta msgs depois
sleep(1);
$afterCount=$pdo->query("SELECT COUNT(*) FROM messages WHERE origin='contact'")->fetchColumn();
$newMsg=$pdo->query("SELECT * FROM messages WHERE origin='contact' ORDER BY id DESC LIMIT 1")->fetch();

// Verifica log
$logFile=__DIR__.'/storage/logs/webhook_debug.log';
$logExists=file_exists($logFile);
$logContent=$logExists?file_get_contents($logFile):'';
$logLines=strlen($logContent)>0?substr_count($logContent,"\n"):0;

?><!DOCTYPE html><html><head><meta charset="UTF-8"><title>Test Webhook</title>
<style>body{font-family:monospace;background:#0f172a;color:#e2e8f0;padding:20px;font-size:13px}
h2{color:#7dd3fc;margin-bottom:16px}.card{background:#1e293b;border-radius:8px;padding:14px;margin-bottom:10px}
.ok{color:#4ade80;font-weight:700}.err{color:#f87171;font-weight:700}
.row{display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid #0f172a}
pre{background:#0f172a;padding:10px;border-radius:4px;white-space:pre-wrap;color:#94a3b8;margin-top:8px;font-size:11px}
.btn{display:inline-block;padding:10px 22px;border-radius:6px;font-weight:700;text-decoration:none;color:#fff;background:#1a6cf6;margin-top:10px;font-family:sans-serif}</style>
</head><body>
<h2>🧪 Teste Direto do Webhook</h2>

<div class="card">
<div class="row"><span>URL testada</span><span style="color:#7dd3fc;font-size:11px"><?=$webhookUrl?></span></div>
<div class="row"><span>HTTP Response</span><span class="<?=$code==200?'ok':'err'?>"><?=$code?> <?=$err?:''?></span></div>
<div class="row"><span>Resposta do webhook</span><span><?=htmlspecialchars($resp)?></span></div>
<div class="row"><span>Msgs contact ANTES</span><span><?=$beforeCount?></span></div>
<div class="row"><span>Msgs contact DEPOIS</span><span class="<?=$afterCount>$beforeCount?'ok':'err'?>"><?=$afterCount?> <?=$afterCount>$beforeCount?'✅ +1 criada':'❌ não criou'?></span></div>
</div>

<?php if($newMsg): ?>
<div class="card">
<p style="color:#4ade80;margin-bottom:8px">✅ Última mensagem do contato:</p>
<div class="row"><span>ID</span><span><?=$newMsg['id']?></span></div>
<div class="row"><span>Conteúdo</span><span><?=htmlspecialchars($newMsg['content_text']??'')?></span></div>
<div class="row"><span>Criada em</span><span><?=$newMsg['created_at']?></span></div>
</div>
<?php endif; ?>

<div class="card">
<div class="row"><span>Arquivo de log</span><span class="<?=$logExists?'ok':'err'?>"><?=$logExists?'✅ existe':'❌ NÃO existe'?></span></div>
<div class="row"><span>Linhas no log</span><span><?=$logLines?></span></div>
<?php if($logContent): ?>
<pre><?=htmlspecialchars(substr($logContent,-1000))?></pre>
<?php endif; ?>
</div>

<?php if($afterCount>$beforeCount): ?>
<div class="card" style="background:#064e3b;border:1px solid #059669">
<p class="ok">✅ WEBHOOK FUNCIONANDO! Mensagem salva no banco.</p>
<p style="margin-top:8px;color:#94a3b8">O Z-API está configurado corretamente. Role para baixo no painel do Z-API e clique em <b>Salvar</b>.</p>
<a href="/" class="btn" style="background:#059669">🚀 Abrir ZapCRM</a>
</div>
<?php else: ?>
<div class="card" style="background:#450a0a;border:1px solid #dc2626">
<p class="err">❌ Webhook não salvou mensagem. Erro:</p>
<pre><?=htmlspecialchars($resp)?></pre>
</div>
<?php endif; ?>

</body></html>
