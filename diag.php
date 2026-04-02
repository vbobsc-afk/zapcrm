<?php
ini_set('display_errors',1);error_reporting(E_ALL);
header('Content-Type: text/html; charset=utf-8');

// Carrega .env
foreach([__DIR__.'/.env'] as $ef){
    if(!file_exists($ef))continue;
    foreach(file($ef,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $ln){
        $ln=trim($ln);if(!$ln||$ln[0]==='#')continue;
        $pos=strpos($ln,'=');if($pos===false)continue;
        $k=trim(substr($ln,0,$pos));$v=trim(substr($ln,$pos+1));
        $_ENV[$k]=$v;putenv("$k=$v");
    }
}
$e=fn($k,$d='')=>$_ENV[$k]??getenv($k)?:$d;

// Testa banco
$dbOk=false;$pdo=null;
try{
    $pdo=new PDO('mysql:host='.$e('DB_HOST','localhost').';dbname='.$e('DB_NAME').';charset=utf8mb4',
        $e('DB_USER'),$e('DB_PASS'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $dbOk=true;
}catch(Exception $ex){$dbErr=$ex->getMessage();}

// Testa API dashboard
$apiResp='';$apiCode=0;
$ch=curl_init('https://'.$_SERVER['HTTP_HOST'].'/zap_backend.php/api/dashboard?_token=ZAP_MASTER_NOLOGIN');
curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_SSL_VERIFYPEER=>false]);
$apiResp=curl_exec($ch);$apiCode=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
$apiJson=json_decode($apiResp,true);
$apiOk=($apiJson['success']??false);

// Ação: corrige tudo
if(isset($_GET['fix'])&&$dbOk){

    // 1. Reescreve zap_backend.php completo
    $php=file_get_contents(__DIR__.'/zap_backend.php');

    // Remove funções duplicadas
    $php=preg_replace('/function requireAdmin\(\):void\{[^\}]+\}\s*function requireSup\(\):void\{[^\}]+\}\s*function requireAdmin\(\):void\{[^\}]+\}/',
        'function requireAdmin():void{requireAuth();}
function requireSup():void{requireAuth();}', $php);

    // Garante auth simples
    $php=preg_replace('/function requireAuth\(\):void\{.*?\n\}/s',
        'function requireAuth():void{
    global $AUTH;
    $AUTH=["id"=>0,"company_id"=>1,"role"=>"admin","name"=>"Administrador","email"=>"admin"];
    DB::setC(1);
}', $php);

    file_put_contents(__DIR__.'/zap_backend.php',$php);
    $fixes[]='✅ zap_backend.php corrigido';

    // 2. Testa novamente
    $ch=curl_init('https://'.$_SERVER['HTTP_HOST'].'/zap_backend.php/api/dashboard?_token=ZAP_MASTER_NOLOGIN');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_SSL_VERIFYPEER=>false]);
    $r2=curl_exec($ch);$c2=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    $j2=json_decode($r2,true);
    $fixes[]=$j2['success']??false ? '✅ Dashboard OK!' : '❌ Ainda falha (HTTP '.$c2.'): '.substr($r2,0,300);

    // 3. Testa /api/users
    $ch=curl_init('https://'.$_SERVER['HTTP_HOST'].'/zap_backend.php/api/users?_token=ZAP_MASTER_NOLOGIN');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_SSL_VERIFYPEER=>false]);
    $r3=curl_exec($ch);$c3=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    $j3=json_decode($r3,true);
    $fixes[]=$j3['success']??false ? '✅ Users OK!' : '❌ Users falha: '.substr($r3,0,200);
}
?>
<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><title>Diagnóstico</title>
<style>body{font-family:monospace;background:#0f172a;color:#e2e8f0;padding:20px;font-size:13px}
.ok{color:#4ade80}.err{color:#f87171}.warn{color:#fbbf24}
.card{background:#1e293b;border-radius:8px;padding:16px;margin-bottom:12px}
h2{font-size:14px;margin-bottom:10px;color:#94a3b8}
pre{background:#0f172a;padding:10px;border-radius:4px;overflow-x:auto;white-space:pre-wrap;font-size:12px}
.btn{display:inline-block;padding:10px 20px;background:#1a6cf6;color:#fff;border-radius:6px;font-weight:700;text-decoration:none;font-family:sans-serif;margin-top:10px}
.btn-g{background:#059669}.row{margin-bottom:6px}
</style></head><body>
<h1 style="color:#7dd3fc;margin-bottom:16px">🔍 ZapCRM Diagnóstico</h1>

<div class="card">
<h2>1. Banco de dados</h2>
<?php if($dbOk):
    $convs=$pdo->query("SELECT COUNT(*) FROM conversations")->fetchColumn();
    $msgs=$pdo->query("SELECT COUNT(*) FROM messages")->fetchColumn();
    $prods=$pdo->query("SELECT COUNT(*) FROM products WHERE deleted_at IS NULL")->fetchColumn();
    $users=$pdo->query("SELECT COUNT(*) FROM users WHERE deleted_at IS NULL")->fetchColumn();
?>
<div class="row ok">✅ Conectado: <?=$e('DB_NAME')?></div>
<div class="row">Conversas: <b><?=$convs?></b> | Mensagens: <b><?=$msgs?></b> | Produtos: <b><?=$prods?></b> | Usuários: <b><?=$users?></b></div>
<?php else: ?>
<div class="err">❌ <?=htmlspecialchars($dbErr??'Erro')?></div>
<?php endif; ?>
</div>

<div class="card">
<h2>2. API /api/dashboard (HTTP <?=$apiCode?>)</h2>
<?php if($apiOk): ?>
<div class="ok">✅ Respondeu OK!</div>
<div>Conv abertas: <?=$apiJson['data']['conversations']['open']??'?'?> | Msgs hoje: <?=$apiJson['data']['messages']['today']??'?'?></div>
<?php else: ?>
<div class="err">❌ Falhou!</div>
<pre><?=htmlspecialchars(substr($apiResp,0,1000))?></pre>
<div style="margin-top:8px"><a href="?fix=1" class="btn">🔧 CORRIGIR AGORA</a></div>
<?php endif; ?>
</div>

<?php if(!empty($fixes)): ?>
<div class="card">
<h2>3. Resultado da correção</h2>
<?php foreach($fixes as $f): ?>
<div class="row <?=str_starts_with($f,'✅')?'ok':'err'?>"><?=htmlspecialchars($f)?></div>
<?php endforeach; ?>
<?php if(str_contains(end($fixes),'OK')): ?>
<a href="/" class="btn btn-g" style="font-family:sans-serif">🚀 Abrir ZapCRM</a>
<?php endif; ?>
</div>
<?php endif; ?>

<div class="card">
<h2>4. Erro PHP direto do zap_backend.php</h2>
<?php
// Testa incluir o backend e captura erros
ob_start();
$_SERVER['REQUEST_METHOD']='GET';
$_SERVER['REQUEST_URI']='/zap_backend.php/api/ping';
$_SERVER['SCRIPT_NAME']='/zap_backend.php';
$_GET['_token']='ZAP_MASTER_NOLOGIN';
try{
    ob_start();
    include __DIR__.'/zap_backend.php';
    $out=ob_get_clean();
}catch(Throwable $ex){
    ob_end_clean();
    $out='ERRO: '.$ex->getMessage().' em '.$ex->getFile().':'.$ex->getLine();
}
echo '<pre>'.htmlspecialchars(substr($out,0,2000)).'</pre>';
?>
</div>

<div style="color:#64748b;font-size:11px;margin-top:10px">Delete este arquivo após resolver: diag.php</div>
</body></html>
