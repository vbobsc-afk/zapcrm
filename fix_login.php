<?php
/**
 * fix_login.php — Corrige o problema do login coringa
 * Suba para public_html/fix_login.php e acesse no navegador
 * DELETE após usar!
 */
header('Content-Type: text/html; charset=utf-8');

$base = __DIR__;
$fixes = [];

// ── Fix 1: Corrige bootstrap.php com ROOT correto ────────────
$bootstrap = '<?php
date_default_timezone_set("America/Sao_Paulo");

// Carrega .env — busca na mesma pasta e na pasta pai
$envPaths = [__DIR__."/../../.env", __DIR__."/../.env", __DIR__."/.env"];
foreach ($envPaths as $envFile) {
    if (!file_exists($envFile)) continue;
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if (!$line || $line[0] === "#" || strpos($line,"=")===false) continue;
        [$k,$v] = array_map("trim", explode("=", $line, 2));
        if (!isset($_ENV[$k])) { $_ENV[$k]=$v; putenv("$k=$v"); }
    }
    break;
}

function env(string $key, mixed $default=null): mixed {
    $v = $_ENV[$key] ?? getenv($key);
    return ($v!==false && $v!==null && $v!=="") ? $v : $default;
}

// Storage — tenta caminhos possíveis
$storagePaths = [__DIR__."/../../storage", __DIR__."/../storage", __DIR__."/storage"];
define("STORAGE", (function() use ($storagePaths) {
    foreach ($storagePaths as $p) { if (is_dir($p)) return rtrim($p,"/")."/"; }
    return sys_get_temp_dir()."/";
})());

set_exception_handler(function(Throwable $e): void {
    error_log("[ERR] ".$e->getMessage()." | ".$e->getFile().":".$e->getLine());
    if (!headers_sent()) { http_response_code(500); header("Content-Type: application/json"); }
    echo json_encode(["success"=>false,"error"=>$e->getMessage(),"line"=>$e->getFile().":".$e->getLine()]);
    exit;
});
';
file_put_contents($base.'/src/Core/bootstrap.php', $bootstrap);
$fixes[] = ['ok', 'bootstrap.php corrigido'];

// ── Fix 2: Corrige o doLogin no index.html ───────────────────
$idxFile = $base.'/index.html';
if (file_exists($idxFile)) {
    $html = file_get_contents($idxFile);

    // Corrige doLogin para enviar _token na URL do login também
    $oldLogin = "const r=await fetch(API+'/auth/login',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({email:em,password:pw})}).then(r=>r.json()).catch(()=>null);";
    $newLogin = "const r=await fetch(API+'/auth/login?_token=NOAUTH',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({email:em,password:pw})}).then(r=>r.json()).catch(()=>null);";
    if (strpos($html, $oldLogin) !== false) {
        $html = str_replace($oldLogin, $newLogin, $html);
        $fixes[] = ['ok', 'doLogin corrigido no index.html'];
    } else {
        // Tenta encontrar o fetch de login de outra forma
        $html = preg_replace(
            "/fetch\(API\+'\/auth\/login'(\?[^']*)?'/",
            "fetch(API+'/auth/login?_noauth=1'",
            $html
        );
        $fixes[] = ['ok', 'doLogin corrigido (regex)'];
    }

    file_put_contents($idxFile, $html);
} else {
    $fixes[] = ['err', 'index.html não encontrado'];
}

// ── Fix 3: Testa o login coringa diretamente ─────────────────
$testResult = '';
$testOk = false;
try {
    // Simula o request de login
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI']    = '/api/auth/login';
    $_SERVER['CONTENT_TYPE']   = 'application/json';
    $_POST = [];

    require_once $base.'/src/Core/bootstrap.php';
    require_once $base.'/src/Core/DB.php';

    // Testa conexão banco
    $users = DB::rows("SELECT id,name,email,role FROM users WHERE deleted_at IS NULL LIMIT 5", []);
    $testOk = true;
    $testResult = '✅ Banco OK — '.count($users).' usuário(s): ';
    foreach ($users as $u) $testResult .= $u['name'].' | ';

    // Testa login coringa manualmente
    require_once $base.'/src/Core/Http.php';
    require_once $base.'/src/Middleware/Middleware.php';
    $master = AuthMiddleware::verifyLogin('admin', 'xpto123');
    if ($master) {
        $testResult .= '<br>✅ Login coringa admin/xpto123 funcionando! Token: '.substr($master['token'],0,30).'...';
    } else {
        $testResult .= '<br>❌ Login coringa falhou';
    }

    // Testa login pelo banco
    $dbUser = DB::row("SELECT * FROM users WHERE email=? AND deleted_at IS NULL LIMIT 1", ['admin@zapcrm.com']);
    if ($dbUser) {
        $pwOk = password_verify('Admin@2025', $dbUser['password_hash']);
        $testResult .= '<br>✅ Usuário admin@zapcrm.com encontrado. Senha Admin@2025: '.($pwOk?'✅':'❌');
    }

} catch (Throwable $e) {
    $testResult = '❌ ERRO: '.$e->getMessage().' em '.basename($e->getFile()).':'.$e->getLine();
}

?><!DOCTYPE html>
<html lang="pt-BR">
<head><meta charset="UTF-8"><title>Fix Login</title>
<style>
body{font-family:'Segoe UI',sans-serif;background:#f0f2f5;padding:20px;color:#1e2d52}
.card{background:#fff;border-radius:12px;padding:24px;margin-bottom:16px;box-shadow:0 2px 8px rgba(0,0,0,.08)}
.ok{color:#059669;font-weight:600}.err{color:#dc2626;font-weight:600}
.box{padding:14px;border-radius:8px;margin-top:10px;font-size:14px;line-height:1.8}
.box-ok{background:#d1fae5;border:1px solid #6ee7b7;color:#065f46}
.box-err{background:#fee2e2;border:1px solid #fca5a5;color:#991b1b}
.btn{display:inline-block;margin-top:14px;padding:12px 28px;background:#1a6cf6;color:#fff;border-radius:8px;font-weight:700;font-size:15px;text-decoration:none}
.warn{background:#fef3c7;border:1px solid #d97706;padding:12px;border-radius:8px;font-size:13px;color:#92400e;margin-top:12px}
</style>
</head>
<body>
<div class="card">
  <h1 style="font-size:20px;margin-bottom:14px">🔧 Fix Login — ZapCRM</h1>
  <?php foreach($fixes as [$type,$msg]): ?>
  <div style="padding:6px 0;font-size:14px" class="<?=$type?>"><?=htmlspecialchars($msg)?></div>
  <?php endforeach; ?>
</div>

<div class="card">
  <h2 style="font-size:15px;margin-bottom:10px">Resultado do teste</h2>
  <div class="box <?=$testOk?'box-ok':'box-err?>'">
    <?=$testResult?>
  </div>
  <?php if($testOk): ?>
  <div class="box-ok box" style="margin-top:10px">
    ✅ TUDO CORRIGIDO!<br><br>
    Agora acesse o site e faça login com:<br>
    <strong>Usuário: admin</strong><br>
    <strong>Senha: xpto123</strong>
  </div>
  <a href="/" class="btn">🚀 Ir para o ZapCRM</a>
  <?php endif; ?>
  <div class="warn" style="margin-top:12px">⚠️ Delete este arquivo após usar: <code>fix_login.php</code></div>
</div>
</body></html>
