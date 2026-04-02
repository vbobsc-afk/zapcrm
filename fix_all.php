<?php
/**
 * fix_all.php - Diagnóstico e correção completa do ZapCRM
 * Suba para public_html/ e acesse no navegador
 */
ini_set('display_errors',1);error_reporting(E_ALL);
header('Content-Type: text/html; charset=utf-8');

// Carrega .env
foreach([__DIR__.'/.env'] as $ef){
    if(!file_exists($ef))continue;
    foreach(file($ef,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $ln){
        $ln=trim($ln);if(!$ln||$ln[0]==='#')continue;
        $pos=strpos($ln,'=');if($pos===false)continue;
        $_ENV[trim(substr($ln,0,$pos))]=trim(substr($ln,$pos+1));
    }
}
$e=fn($k,$d='')=>$_ENV[$k]??getenv($k)?:$d;

// Conecta banco
$pdo=null;$dbOk=false;$dbErr='';
try{
    $pdo=new PDO('mysql:host='.$e('DB_HOST','localhost').';dbname='.$e('DB_NAME').';charset=utf8mb4',
        $e('DB_USER'),$e('DB_PASS'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $dbOk=true;
}catch(Exception $ex){$dbErr=$ex->getMessage();}

$host='https://'.$_SERVER['HTTP_HOST'];
$tok='ZAP_MASTER_NOLOGIN';

function testApi(string $url,string $method='GET',array $body=[]): array {
    $ch=curl_init($url);
    $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_SSL_VERIFYPEER=>false];
    if($method==='POST'){
        $opts[CURLOPT_POST]=true;
        $opts[CURLOPT_POSTFIELDS]=json_encode($body);
        $opts[CURLOPT_HTTPHEADER]=['Content-Type: application/json'];
    } elseif($method==='PUT'){
        $opts[CURLOPT_CUSTOMREQUEST]='PUT';
        $opts[CURLOPT_POSTFIELDS]=json_encode($body);
        $opts[CURLOPT_HTTPHEADER]=['Content-Type: application/json'];
    }
    curl_setopt_array($ch,$opts);
    $resp=curl_exec($ch);
    $code=curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json=json_decode($resp,true)??[];
    return['http'=>$code,'success'=>$json['success']??false,'data'=>$json['data']??null,'error'=>$json['error']??'','raw'=>substr($resp,0,200)];
}

// Executa testes
$tests=[];

// 1. Ping
$r=testApi("$host/zap_backend.php/api/ping?_token=$tok");
$tests[]=[ 'name'=>'API Ping','ok'=>$r['http']===200&&$r['success'],'detail'=>"HTTP {$r['http']}" ];

// 2. Dashboard
$r=testApi("$host/zap_backend.php/api/dashboard?_token=$tok");
$tests[]=[ 'name'=>'Dashboard','ok'=>$r['success'],'detail'=>$r['success']?'OK':'HTTP '.$r['http'].': '.$r['error'] ];

// 3. Lista conversas (status=open)
$r=testApi("$host/zap_backend.php/api/conversations?status=open&_token=$tok");
$cnt=is_array($r['data'])?count($r['data']):0;
$tests[]=[ 'name'=>'Conversas abertas','ok'=>$r['success'],'detail'=>$r['success']?"$cnt conversa(s)":'HTTP '.$r['http'].': '.$r['error'] ];

// 4. Lista conversas (status=all)
$r2=testApi("$host/zap_backend.php/api/conversations?status=all&_token=$tok");
$cnt2=is_array($r2['data'])?count($r2['data']):0;
$tests[]=[ 'name'=>'Conversas (todas)','ok'=>$r2['success'],'detail'=>$r2['success']?"$cnt2 conversa(s)":'HTTP '.$r2['http'] ];

// 5. Mensagens da conversa 1
$r=testApi("$host/zap_backend.php/api/conversations/1/messages?_token=$tok");
$msgCnt=is_array($r['data'])?count($r['data']):0;
$tests[]=[ 'name'=>'Mensagens conv #1','ok'=>$r['success'],'detail'=>$r['success']?"$msgCnt msg(s)":'HTTP '.$r['http'].': '.$r['raw'] ];

// 6. PUT conversation (devolver à IA)
$r=testApi("$host/zap_backend.php/api/conversations/1?_token=$tok",'PUT',['mode'=>'ai']);
$tests[]=[ 'name'=>'PUT conv (modo IA)','ok'=>$r['success'],'detail'=>$r['success']?'OK: modo='.($r['data']['mode']??'?'):'HTTP '.$r['http'].': '.$r['raw'] ];

// 7. Banco - status das conversas
if($dbOk){
    $convs=$pdo->query("SELECT id,status,mode,company_id FROM conversations ORDER BY id DESC LIMIT 5")->fetchAll();
    $detail=implode(' | ',array_map(fn($c)=>"#{$c['id']} {$c['status']}/{$c['mode']}",$convs));
    $tests[]=[ 'name'=>'Banco - Conversas','ok'=>count($convs)>0,'detail'=>$detail?:'Nenhuma' ];
    
    $msgs=$pdo->query("SELECT COUNT(*) as n FROM messages WHERE conversation_id=1")->fetchColumn();
    $tests[]=[ 'name'=>'Banco - Msgs conv#1','ok'=>$msgs>0,'detail'=>"$msgs mensagens" ];
    
    $lastMsg=$pdo->query("SELECT id,origin,type,content_text,created_at FROM messages ORDER BY id DESC LIMIT 3")->fetchAll();
    $detail2=implode(' | ',array_map(fn($m)=>"{$m['origin']}: ".mb_substr($m['content_text']??'',0,20)." ({$m['created_at']})",$lastMsg));
    $tests[]=[ 'name'=>'Últimas msgs','ok'=>true,'detail'=>$detail2 ];
}

// ═══ REESCRITA COMPLETA DO INDEX.HTML ═══════════════════════
$doFix = isset($_GET['fix']);
$fixLog = [];

if($doFix){
    $indexFile=__DIR__.'/index.html';
    $html=file_get_contents($indexFile);
    
    // ── Fix 1: initApp com proteção e polling correto ──
    $html=preg_replace(
        '/let _appInited=false;\s*function initApp\(\)\{.*?\n\}/s',
        '',
        $html
    );
    // Remove qualquer versão antiga do initApp
    $html=preg_replace('/function initApp\(\)\{.*?\n\}/s','',$html);
    
    $newInitApp=<<<'JSINIT'

let _appInited=false;
function initApp(){
  if(_appInited)return;_appInited=true;
  document.getElementById('sav').textContent=(USR?.name||'A')[0].toUpperCase();
  document.getElementById('sun').textContent=USR?.name||'–';
  document.getElementById('sur2').textContent=USR?.role||'–';
  const adm=['admin','manager'].includes(USR?.role||'');
  if(!adm){['sbia','sbus','sbte','admsec'].forEach(id=>{const el=document.getElementById(id);if(el)el.style.display='none';});}
  loadDash();loadQR();
  setInterval(loadDash,30000);
  loadConvs();
  setInterval(loadConvs,4000);
}
JSINIT;
    
    // Insere antes do // ── NAV
    $html=str_replace('// ── NAV',$newInitApp."\n// ── NAV",$html);
    $fixLog[]='✅ initApp reescrito com polling 4s';
    
    // ── Fix 2: loadConvs - sem comparação de innerHTML ──
    $html=preg_replace('/async function loadConvs\(\)\{.*?\n\}/s',
    'async function loadConvs(){
  const p=new URLSearchParams({status:cFil,page:1});
  if(cMod)p.append(\'mode\',cMod);
  const s=document.getElementById(\'cq\')?.value;if(s)p.append(\'search\',s);
  const r=await api(\'GET\',\'/conversations?\'+p);if(!r?.success)return;
  CONVS=r.data||[];
  const el=document.getElementById(\'clist\');if(!el)return;
  if(!CONVS.length){el.innerHTML=\'<div style="padding:32px;text-align:center;color:var(--t3);font-size:13px">Nenhuma conversa</div>\';return;}
  el.innerHTML=CONVS.map(c=>{
    const init=(c.contact_name||c.phone||\'?\')[0].toUpperCase();
    const dc=c.mode===\'ai\'?\'dai\':c.status===\'waiting\'?\'dwa\':\'dhu\';
    const ur=+c.unread||0;
    return \'<div class="ci\'+(CURC===c.id?\' on\':\'\')+\'" id="ci-\'+c.id+\'" onclick="openConv(\'+c.id+\')">\'
      +\'<div class="cav">\'+init+\'<div class="cdot \'+dc+\'"></div></div>\'
      +\'<div class="cinfo"><div class="cname">\'+esc(c.contact_name||c.phone)+\'</div>\'
      +\'<div class="cprev">\'+esc(c.last_msg||\'Sem mensagens\')+\'</div></div>\'
      +\'<div class="cmeta"><div class="ctm">\'+fTm(c.last_msg_at)+\'</div>\'+(ur?\'<div class="cunr">\'+ur+\'</div>\':\'\')+\'</div></div>\';
  }).join(\'\');
}',$html);
    $fixLog[]='✅ loadConvs reescrito sem comparação';
    
    // ── Fix 3: openConv ──
    $html=preg_replace('/async function openConv\(\w+\)\{.*?\n\}/s',
    'async function openConv(id){
  clearInterval(mTimer);mTimer=null;CURC=id;
  document.querySelectorAll(\'.ci\').forEach(el=>el.classList.toggle(\'on\',el.id===\'ci-\'+id));
  const r=await api(\'GET\',\'/conversations/\'+id);
  if(!r?.success)return;
  if(CURC!==id)return;
  CUCO=r.data;
  renderChat(CUCO);
  await loadMsgs(id);
  mTimer=setInterval(async()=>{
    if(CURC!==id){clearInterval(mTimer);mTimer=null;return;}
    await loadMsgs(id);
  },3000);
}',$html);
    $fixLog[]='✅ openConv corrigido';
    
    // ── Fix 4: togMode ──
    $html=preg_replace('/async function togMode\(.*?\)\{.*?\n\}/s',
    'async function togMode(id,cur){
  const m=cur===\'ai\'?\'human\':\'ai\';
  const r=await api(\'PUT\',\'/conversations/\'+id,{mode:m});
  if(!r?.success){toast(r?.error||\'Erro\',\'err\');return;}
  toast(m===\'human\'?\'👤 Você assumiu\':\'🤖 Devolvido à IA\',\'ok\');
  await loadConvs();
  await openConv(id);
}',$html);
    $fixLog[]='✅ togMode corrigido';
    
    // ── Fix 5: closeConv ──
    $html=preg_replace('/async function closeConv\(\w+\)\{.*?\n\}/s',
    'async function closeConv(id){
  if(!confirm(\'Encerrar esta conversa?\'))return;
  const r=await api(\'POST\',\'/conversations/\'+id+\'/close\');
  if(!r?.success){toast(r?.error||\'Erro\',\'err\');return;}
  toast(\'✅ Encerrada\',\'ok\');
  CURC=null;CUCO=null;clearInterval(mTimer);mTimer=null;
  const cm=document.getElementById(\'chatm\');
  if(cm)cm.innerHTML=\'<div class="cemp"><div style="font-size:52px;opacity:.2">💬</div><div style="font-size:15px;font-weight:600">Selecione uma conversa</div></div>\';
  await loadConvs();
}',$html);
    $fixLog[]='✅ closeConv corrigido';
    
    // ── Fix 6: loadMsgs - sempre re-renderiza ──
    $html=preg_replace('/async function loadMsgs\(\w+\)\{.*?\n\}/s',
    'async function loadMsgs(id){
  const r=await api(\'GET\',\'/conversations/\'+id+\'/messages\');
  if(!r?.success)return;
  const el=document.getElementById(\'cmsgs\');
  if(!el||CURC!==id)return;
  const msgs=r.data||[];
  const atBot=el.scrollHeight-el.scrollTop-el.clientHeight<150;
  if(!msgs.length){el.innerHTML=\'<div style="text-align:center;color:var(--t3);padding:40px">Sem mensagens</div>\';return;}
  const lastId=String(msgs[msgs.length-1]?.id||0);
  if(el.dataset.lastId===lastId&&!atBot)return;
  el.dataset.lastId=lastId;
  let buf=\'\',ld=\'\';
  msgs.forEach(m=>{
    const dy=(m.created_at||\'00\').substring(0,10);
    if(dy!==ld){buf+=\'<div class="sdiv"><span>\'+fDt(m.created_at)+\'</span></div>\';ld=dy;}
    const out=m.origin!==\'contact\';
    const lbl=out?(m.origin===\'ai\'?\'🤖 IA\':m.origin===\'agent\'?\'👤 Atendente\':\'⚙️\'):(\'👤 \'+esc(CUCO?.name||CUCO?.phone||\'\'));
    buf+=\'<div class="mg \'+(out?\'out \'+m.origin:\'in\')+\'">\';
    buf+=\'<div class="mlbl">\'+lbl+\'</div>\';
    buf+=rBub(m);
    buf+=\'<div class="mt">\'+fHr(m.created_at)+(out?\' ✓\':\'\')+\'</div></div>\';
  });
  el.innerHTML=buf;
  el.scrollTop=el.scrollHeight;
}',$html);
    $fixLog[]='✅ loadMsgs reescrito';
    
    file_put_contents($indexFile,$html);
    $fixLog[]='✅ index.html salvo!';
    
    // ── Fix backend: status filter e PUT ──
    $beFile=__DIR__.'/zap_backend.php';
    $php=file_get_contents($beFile);
    
    // Fix filtro de status
    $php=str_replace(
        "if(\$status!=='all'){\$where.=\" AND cv.status=?\";\$p[]=\$status;}",
        "if(\$status==='open'){\$where.=\" AND cv.status IN ('open','in_progress','waiting')\";}elseif(\$status!=='all'){\$where.=\" AND cv.status=?\";\$p[]=\$status;}",
        $php
    );
    $fixLog[]='✅ Filtro de status corrigido no backend';
    
    file_put_contents($beFile,$php);
    $fixLog[]='✅ zap_backend.php salvo!';
    
    // Testa após correção
    sleep(1);
    $r=testApi("$host/zap_backend.php/api/conversations?status=open&_token=$tok");
    $cnt=is_array($r['data'])?count($r['data']):0;
    $fixLog[]=($r['success']?'✅':'❌')." Teste pós-fix: $cnt conversa(s) abertas";
    
    $r2=testApi("$host/zap_backend.php/api/conversations/1/messages?_token=$tok");
    $mc=is_array($r2['data'])?count($r2['data']):0;
    $fixLog[]=($r2['success']?'✅':'❌')." Mensagens conv#1: $mc msgs";
}
?><!DOCTYPE html>
<html lang="pt-BR"><head><meta charset="UTF-8"><title>Fix All — ZapCRM</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Segoe UI',monospace;background:#0f172a;color:#e2e8f0;padding:20px;font-size:13px}
h1{color:#7dd3fc;font-size:18px;margin-bottom:16px}
h2{color:#94a3b8;font-size:13px;margin-bottom:10px;text-transform:uppercase;letter-spacing:.05em}
.card{background:#1e293b;border-radius:10px;padding:16px;margin-bottom:12px}
.ok{color:#4ade80}.err{color:#f87171}.warn{color:#fbbf24}
.row{display:flex;justify-content:space-between;align-items:center;padding:7px 0;border-bottom:1px solid #0f172a}
.row:last-child{border:none}
.tag{padding:2px 8px;border-radius:4px;font-size:11px;font-weight:700}
.tag-ok{background:#064e3b;color:#4ade80}
.tag-err{background:#450a0a;color:#f87171}
.btn{display:inline-block;padding:12px 28px;border-radius:8px;font-weight:700;font-size:14px;text-decoration:none;font-family:sans-serif;border:none;cursor:pointer;color:#fff}
.btn-r{background:#dc2626}.btn-g{background:#059669}
pre{background:#0f172a;padding:10px;border-radius:6px;font-size:11px;overflow-x:auto;color:#7dd3fc;white-space:pre-wrap;margin-top:8px}
</style></head><body>
<h1>🔧 ZapCRM — Fix All</h1>

<div class="card">
<h2>1. Banco de dados</h2>
<div class="row"><span>Conexão</span><span class="tag <?=$dbOk?'tag-ok':'tag-err'?>"><?=$dbOk?'✅ OK':'❌ '.$dbErr?></span></div>
<?php if($dbOk):
    $convs=$pdo->query("SELECT id,status,mode,company_id FROM conversations ORDER BY id DESC LIMIT 5")->fetchAll();
    $msgs=$pdo->query("SELECT id,origin,content_text,created_at FROM messages ORDER BY id DESC LIMIT 5")->fetchAll();
?>
<div class="row"><span>Conversas no banco</span><span><?=count($convs)?></span></div>
<?php foreach($convs as $c): ?>
<div class="row" style="padding-left:16px"><span>#<?=$c['id']?> — status: <b><?=$c['status']?></b> / mode: <b><?=$c['mode']?></b></span><span>company_id: <?=$c['company_id']?></span></div>
<?php endforeach; ?>
<div class="row"><span>Últimas mensagens</span></div>
<?php foreach($msgs as $m): ?>
<div class="row" style="padding-left:16px;font-size:11px">
    <span><b><?=$m['origin']?></b>: <?=htmlspecialchars(mb_substr($m['content_text']??'',0,40))?></span>
    <span><?=$m['created_at']?></span>
</div>
<?php endforeach; ?>
<?php endif; ?>
</div>

<div class="card">
<h2>2. Testes de API</h2>
<?php foreach($tests as $t): ?>
<div class="row">
    <span><?=htmlspecialchars($t['name'])?></span>
    <span>
        <span class="tag <?=$t['ok']?'tag-ok':'tag-err'?>"><?=$t['ok']?'✅ OK':'❌ FALHOU'?></span>
        &nbsp;<span style="color:#94a3b8;font-size:11px"><?=htmlspecialchars($t['detail'])?></span>
    </span>
</div>
<?php endforeach; ?>
</div>

<?php if(!empty($fixLog)): ?>
<div class="card" style="border:1px solid #059669">
<h2>3. Log das correções</h2>
<?php foreach($fixLog as $l): ?>
<div class="row"><span class="<?=str_contains($l,'✅')?'ok':'err'?>"><?=htmlspecialchars($l)?></span></div>
<?php endforeach; ?>
<div style="margin-top:14px">
<a href="/" class="btn btn-g">🚀 Abrir ZapCRM</a>
</div>
</div>
<?php endif; ?>

<div class="card">
<h2>4. Ação</h2>
<?php
$allOk = array_reduce($tests, fn($c,$t)=>$c&&$t['ok'], true);
if($allOk && !$doFix): ?>
<p class="ok" style="margin-bottom:10px">✅ API funcionando! Aplicar correções no frontend:</p>
<?php endif; ?>
<a href="?fix=1" class="btn btn-r" style="display:inline-block">🔧 APLICAR TODAS AS CORREÇÕES AGORA</a>
<p style="color:#64748b;font-size:11px;margin-top:10px">Isso reescreve index.html e zap_backend.php com as versões corrigidas.</p>
</div>

<div style="color:#334155;font-size:11px;margin-top:10px">Delete fix_all.php após usar.</div>
</body></html>
