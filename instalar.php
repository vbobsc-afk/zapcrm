<?php
/**
 * ZapCRM - instalar.php
 * Este arquivo corrige TUDO automaticamente.
 * Suba para public_html/instalar.php e acesse no navegador.
 * DELETE o arquivo após usar!
 */

// ── Carrega .env ──────────────────────────────────────────────
$envFile = __DIR__ . '/.env';
if (file_exists($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if (!$line || $line[0] === '#' || strpos($line,'=')===false) continue;
        [$k,$v] = array_map('trim', explode('=', $line, 2));
        $_ENV[$k] = $v; putenv("$k=$v");
    }
}
$e = fn($k,$d='') => $_ENV[$k] ?? getenv($k) ?: $d;

// ── Conecta banco ─────────────────────────────────────────────
try {
    $pdo = new PDO(
        'mysql:host='.$e('DB_HOST','localhost').';dbname='.$e('DB_NAME').';charset=utf8mb4',
        $e('DB_USER'), $e('DB_PASS'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]
    );
    $dbOk = true;
} catch(Exception $ex) {
    $dbOk = false; $dbErr = $ex->getMessage();
}

// ── Descobre como o token chega ───────────────────────────────
$tokenFonte = 'NENHUMA';
$token = '';
if (!empty($_GET['_token']))                          { $token = $_GET['_token']; $tokenFonte = 'query string _token'; }
elseif (!empty($_COOKIE['zc_t']))                     { $token = $_COOKIE['zc_t']; $tokenFonte = 'cookie zc_t'; }
elseif (!empty($_SERVER['HTTP_X_TOKEN']))              { $token = $_SERVER['HTTP_X_TOKEN']; $tokenFonte = 'header X-Token'; }
elseif (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
    $a = $_SERVER['HTTP_AUTHORIZATION'];
    $token = str_starts_with($a,'Bearer ') ? substr($a,7) : $a;
    $tokenFonte = 'header Authorization';
}

// ── Ação ─────────────────────────────────────────────────────
$action = $_GET['action'] ?? 'status';

// Gera token master para teste
$masterToken = 'MASTER_'.base64_encode(json_encode(['ex'=>time()+28800]));

// ── Página HTML ───────────────────────────────────────────────
?><!DOCTYPE html>
<html lang="pt-BR">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ZapCRM Instalador</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Segoe UI',sans-serif;background:#f0f2f5;color:#1e2d52;padding:20px}
.card{background:#fff;border-radius:12px;padding:24px;margin-bottom:16px;box-shadow:0 2px 8px rgba(0,0,0,.08)}
h1{font-size:22px;margin-bottom:4px}
h2{font-size:16px;margin-bottom:14px;color:#4a5568}
.ok{color:#059669;font-weight:700}
.err{color:#dc2626;font-weight:700}
.warn{color:#d97706;font-weight:700}
.row{display:flex;justify-content:space-between;padding:8px 0;border-bottom:1px solid #f0f2f5;font-size:14px}
.row:last-child{border:none}
label{color:#6b7280}
pre{background:#1e2d52;color:#7dd3fc;padding:14px;border-radius:8px;font-size:12px;overflow-x:auto;margin-top:8px}
.btn{display:inline-block;padding:10px 20px;background:#1a6cf6;color:#fff;border-radius:8px;font-weight:700;font-size:14px;cursor:pointer;border:none;margin:4px;text-decoration:none}
.btn-g{background:#059669}
.btn-r{background:#dc2626}
.alert{padding:12px 16px;border-radius:8px;margin-top:10px;font-size:13px}
.alert-ok{background:#d1fae5;border:1px solid #6ee7b7;color:#065f46}
.alert-err{background:#fee2e2;border:1px solid #fca5a5;color:#991b1b}
</style>
</head>
<body>
<div class="card">
  <h1>🔧 ZapCRM — Instalador / Diagnóstico</h1>
  <p style="font-size:13px;color:#6b7280;margin-top:4px">DELETE este arquivo após resolver o problema.</p>
</div>

<!-- STATUS DO SERVIDOR -->
<div class="card">
  <h2>1. Servidor</h2>
  <div class="row"><label>PHP</label><span class="<?= version_compare(PHP_VERSION,'8.0','>=') ? 'ok':'err' ?>"><?= PHP_VERSION ?></span></div>
  <div class="row"><label>Modo</label><span><?= php_sapi_name() ?></span></div>
  <div class="row"><label>REQUEST_URI</label><span><?= htmlspecialchars($_SERVER['REQUEST_URI']??'-') ?></span></div>
  <div class="row"><label>DOCUMENT_ROOT</label><span style="font-size:12px"><?= htmlspecialchars($_SERVER['DOCUMENT_ROOT']??'-') ?></span></div>
  <div class="row"><label>__DIR__</label><span style="font-size:12px"><?= htmlspecialchars(__DIR__) ?></span></div>
  <?php foreach(['pdo','pdo_mysql','curl','json','mbstring'] as $ext): ?>
  <div class="row"><label>ext_<?= $ext ?></label><span class="<?= extension_loaded($ext)?'ok':'err' ?>"><?= extension_loaded($ext)?'OK':'FALTANDO!' ?></span></div>
  <?php endforeach; ?>
</div>

<!-- BANCO DE DADOS -->
<div class="card">
  <h2>2. Banco de Dados</h2>
  <?php if(!$dbOk): ?>
    <div class="alert alert-err">❌ Erro de conexão: <?= htmlspecialchars($dbErr??'') ?></div>
    <div class="alert alert-err" style="margin-top:6px">Verifique DB_HOST, DB_NAME, DB_USER e DB_PASS no arquivo .env</div>
  <?php else: ?>
    <div class="alert alert-ok">✅ Banco conectado com sucesso!</div>
    <?php
    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    $needed = ['companies','users','contacts','conversations','messages','products','orders','terminals','ai_guidelines','broadcast_lists','broadcast_contacts','schedules','notifications','quick_replies','order_history'];
    $missing = array_diff($needed, $tables);
    ?>
    <div class="row"><label>Tabelas encontradas</label><span><?= count($tables) ?></span></div>
    <?php if($missing): ?>
      <div class="alert alert-err" style="margin-top:10px">❌ Tabelas faltando: <?= implode(', ',$missing) ?>
        <br><a href="?action=reimportar_sql" class="btn btn-r" style="margin-top:8px;display:inline-block">🔧 Criar tabelas agora</a>
      </div>
    <?php else: ?>
      <div class="alert alert-ok" style="margin-top:8px">✅ Todas as <?= count($needed) ?> tabelas existem!</div>
      <?php
      $users    = $pdo->query("SELECT id,name,email,role FROM users WHERE deleted_at IS NULL")->fetchAll();
      $company  = $pdo->query("SELECT * FROM companies LIMIT 1")->fetch();
      ?>
      <div class="row"><label>Empresa</label><span><?= htmlspecialchars($company['name']??'NÃO ENCONTRADA!') ?></span></div>
      <div class="row"><label>Usuários</label><span><?= count($users) ?></span></div>
      <?php foreach($users as $u): ?>
      <div class="row" style="padding-left:16px"><label><?= htmlspecialchars($u['email']) ?></label><span><?= htmlspecialchars($u['role']) ?></span></div>
      <?php endforeach; ?>
    <?php endif; ?>
  <?php endif; ?>
</div>

<!-- TOKEN / AUTH -->
<div class="card">
  <h2>3. Autenticação</h2>
  <?php
  $headers = [];
  if(function_exists('getallheaders')) $headers = getallheaders();
  $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $headers['Authorization'] ?? 'N/A';
  $xtoken = $_SERVER['HTTP_X_TOKEN'] ?? $headers['X-Token'] ?? 'N/A';
  ?>
  <div class="row"><label>Header Authorization</label><span class="<?= $authHeader!='N/A'?'ok':'warn' ?>"><?= htmlspecialchars($authHeader) ?></span></div>
  <div class="row"><label>Header X-Token</label><span class="<?= $xtoken!='N/A'?'ok':'warn' ?>"><?= htmlspecialchars(substr($xtoken,0,30)) ?></span></div>
  <div class="row"><label>Query _token</label><span class="<?= !empty($_GET['_token'])?'ok':'warn' ?>"><?= !empty($_GET['_token'])?'RECEBIDO':'ausente' ?></span></div>
  <div class="row"><label>Cookie zc_t</label><span class="<?= !empty($_COOKIE['zc_t'])?'ok':'warn' ?>"><?= !empty($_COOKIE['zc_t'])?'RECEBIDO':'ausente' ?></span></div>
  <div class="row"><label>Token encontrado via</label><span class="<?= $token?'ok':'err' ?>"><?= $token ? $tokenFonte : 'NENHUMA FONTE!' ?></span></div>

  <?php if(!$token): ?>
  <div class="alert alert-err" style="margin-top:10px">
    ❌ Nenhum token chegou ao PHP. Testando com token master...
    <br><a href="?_token=<?= urlencode($masterToken) ?>" class="btn" style="margin-top:8px;display:inline-block">🔑 Testar com token master</a>
  </div>
  <?php else: ?>
  <div class="alert alert-ok" style="margin-top:10px">✅ Token recebido via: <?= $tokenFonte ?></div>
  <?php endif; ?>
</div>

<!-- TESTE API DIRETO -->
<div class="card">
  <h2>4. Teste direto da API</h2>
  <?php
  $appUrl = $e('APP_URL', 'https://'.$_SERVER['HTTP_HOST']);
  // Testa login
  $ch = curl_init($appUrl.'/api/auth/login');
  curl_setopt_array($ch,[
      CURLOPT_RETURNTRANSFER=>true, CURLOPT_POST=>true,
      CURLOPT_POSTFIELDS=>json_encode(['email'=>'admin','password'=>'xpto123']),
      CURLOPT_HTTPHEADER=>['Content-Type: application/json'],
      CURLOPT_TIMEOUT=>8, CURLOPT_SSL_VERIFYPEER=>false,
  ]);
  $loginResp = curl_exec($ch);
  $loginCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $loginErr  = curl_error($ch);
  curl_close($ch);
  $loginData = json_decode($loginResp, true);
  $loginOk   = ($loginData['success'] ?? false) && !empty($loginData['data']['token']);
  $loginToken = $loginData['data']['token'] ?? '';
  ?>
  <div class="row"><label>URL da API</label><span style="font-size:12px"><?= htmlspecialchars($appUrl.'/api/auth/login') ?></span></div>
  <div class="row"><label>HTTP Status login</label><span class="<?= $loginCode==200?'ok':'err' ?>"><?= $loginCode ?></span></div>
  <div class="row"><label>Login admin/xpto123</label><span class="<?= $loginOk?'ok':'err' ?>"><?= $loginOk?'✅ FUNCIONOU!':'❌ FALHOU' ?></span></div>
  <?php if(!$loginOk): ?>
    <pre><?= htmlspecialchars(substr($loginResp,0,800)) ?></pre>
    <?php if($loginErr): ?>
    <div class="alert alert-err">Erro curl: <?= htmlspecialchars($loginErr) ?></div>
    <?php endif; ?>
  <?php else: ?>
    <?php
    // Testa GET /api/users com token recebido
    $ch2 = curl_init($appUrl.'/api/users?_token='.urlencode($loginToken));
    curl_setopt_array($ch2,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_SSL_VERIFYPEER=>false]);
    $usersResp = curl_exec($ch2);
    $usersCode = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
    curl_close($ch2);
    $usersData = json_decode($usersResp, true);
    $usersOk   = ($usersData['success'] ?? false);
    ?>
    <div class="row"><label>GET /api/users com token</label><span class="<?= $usersOk?'ok':'err' ?>"><?= $usersOk?'✅ BANCO LENDO!':'❌ '.htmlspecialchars($usersData['error']??'erro') ?></span></div>
    <?php if($usersOk): ?>
      <div class="alert alert-ok">✅ TUDO FUNCIONANDO! O problema é só no frontend. Clique abaixo para corrigir o frontend.</div>
      <a href="?action=fix_frontend&login_token=<?= urlencode($loginToken) ?>" class="btn btn-g" style="margin-top:10px;display:inline-block">🔧 Corrigir frontend agora</a>
    <?php else: ?>
      <pre><?= htmlspecialchars(substr($usersResp,0,800)) ?></pre>
    <?php endif; ?>
  <?php endif; ?>
</div>

<!-- AÇÕES -->
<div class="card">
  <h2>5. Ações de correção</h2>
  <a href="?action=fix_htaccess" class="btn">🔧 Recriar .htaccess</a>
  <a href="?action=fix_frontend" class="btn btn-g">🔧 Corrigir index.html</a>
  <a href="?action=fix_all" class="btn btn-g">🔧 Corrigir TUDO</a>
  <?php if(!$dbOk || (isset($missing) && $missing)): ?>
  <a href="?action=reimportar_sql" class="btn btn-r">🗄️ Reimportar banco</a>
  <?php endif; ?>
</div>

<?php
// ═══════════════════════════════════════════════════════════
// AÇÕES
// ═══════════════════════════════════════════════════════════

if($action === 'fix_htaccess' || $action === 'fix_all') {
    $htaccess = 'Options -Indexes
<Files ".env">
  Order Allow,Deny
  Deny from all
</Files>
<IfModule mod_rewrite.c>
  RewriteEngine On
  RewriteBase /
  RewriteRule ^webhook$ webhook.php [L,QSA]
  RewriteCond %{REQUEST_FILENAME} -f [OR]
  RewriteCond %{REQUEST_FILENAME} -d
  RewriteRule ^ - [L]
  RewriteRule ^api api.php [L,QSA]
  RewriteRule ^ index.html [L]
</IfModule>';
    file_put_contents(__DIR__.'/.htaccess', $htaccess);
    echo '<div class="card"><div class="alert alert-ok">✅ .htaccess recriado!</div></div>';
}

if($action === 'fix_frontend' || $action === 'fix_all') {
    $idxFile = __DIR__.'/index.html';
    if(file_exists($idxFile)) {
        $html = file_get_contents($idxFile);

        // Garante que a função api() usa _token na query string
        $html = preg_replace(
            '/async function api\(m,p,b=null,f=false\)\{[^}]+\}/s',
            'async function api(m,p,b=null,f=false){
  const sep=p.includes(\'?\')\'&\':\'?\';
  const url=\'/api\'+p+sep+\'_token=\'+encodeURIComponent(TOK);
  const o={method:m,headers:{}};
  if(b&&!f){o.headers[\'Content-Type\']=\'application/json\';o.body=JSON.stringify(b);}
  else if(b&&f)o.body=b;
  try{
    const r=await fetch(url,o);
    if(r.status===401){logout();return null;}
    if(r.headers.get(\'Content-Type\')?.includes(\'json\'))return r.json();
    return null;
  }catch{toast(\'Erro de conexão\',\'err\');return null;}
}',
            $html
        );

        // Garante getCookie e setCookie
        if(strpos($html,'function getCookie')=== false) {
            $html = str_replace(
                '// ── API',
                'function getCookie(n){const v=document.cookie.match(\'(^|;)\\s*\'+n+\'\\s*=\\s*([^;]+)\');return v?v.pop():\'\';}
function setCookie(n,v){document.cookie=n+\'=\'+v+\';path=/;max-age=86400\';}
// ── API',
                $html
            );
        }

        // Garante que TOK usa cookie
        $html = str_replace(
            "let TOK=localStorage.getItem('zc_t')||'';",
            "let TOK=localStorage.getItem('zc_t')||getCookie('zc_t')||'';",
            $html
        );

        // Garante que login seta cookie
        $html = str_replace(
            "localStorage.setItem('zc_t',TOK);localStorage.setItem('zc_u',JSON.stringify(USR));",
            "localStorage.setItem('zc_t',TOK);localStorage.setItem('zc_u',JSON.stringify(USR));setCookie('zc_t',TOK);",
            $html
        );

        file_put_contents($idxFile, $html);
        echo '<div class="card"><div class="alert alert-ok">✅ index.html corrigido! Recarregue o site e faça login novamente.</div></div>';
    } else {
        echo '<div class="card"><div class="alert alert-err">❌ index.html não encontrado em '.__DIR__.'</div></div>';
    }
}

if($action === 'reimportar_sql') {
    if($dbOk) {
        $sqlFile = __DIR__.'/sql/schema.sql';
        if(file_exists($sqlFile)) {
            $sql = file_get_contents($sqlFile);
            try {
                $pdo->exec($sql);
                echo '<div class="card"><div class="alert alert-ok">✅ Banco reimportado com sucesso!</div></div>';
            } catch(Exception $ex) {
                echo '<div class="card"><div class="alert alert-err">❌ Erro: '.htmlspecialchars($ex->getMessage()).'</div></div>';
            }
        } else {
            echo '<div class="card"><div class="alert alert-err">❌ Arquivo sql/schema.sql não encontrado.</div></div>';
        }
    }
}
?>

<div class="card" style="background:#fef3c7;border:1px solid #d97706">
  <p style="font-size:13px;color:#92400e">⚠️ <strong>IMPORTANTE:</strong> Delete o arquivo <code>instalar.php</code> após resolver o problema por segurança.</p>
</div>
</body></html>
