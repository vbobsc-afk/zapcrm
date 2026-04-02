<?php
foreach([__DIR__.'/.env'] as $ef){
    if(!file_exists($ef))continue;
    foreach(file($ef,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $ln){
        $ln=trim($ln);if(!$ln||$ln[0]==='#')continue;
        $pos=strpos($ln,'=');if($pos===false)continue;
        $_ENV[trim(substr($ln,0,$pos))]=trim(substr($ln,$pos+1));
    }
}
$e=fn($k,$d='')=>$_ENV[$k]??getenv($k)?:$d;

function redir(string $token, array $user): void {
    // Redireciona para / passando token na URL - mais confiável que localStorage direto
    $u=urlencode(json_encode($user,JSON_UNESCAPED_UNICODE));
    header("Location: /?t=".urlencode($token)."&u=$u");
    exit;
}

$acao=$_POST['acao']??'';
$msg='';

// ── SEM SENHA ─────────────────────────────────────────────────
if($acao==='bypass'){
    redir('ZAP_'.bin2hex(random_bytes(16)),
          ['id'=>0,'company_id'=>1,'role'=>'admin','name'=>'Administrador','email'=>'admin']);
}

// ── COM SENHA ─────────────────────────────────────────────────
if($acao==='login'){
    $email=strtolower(trim($_POST['email']??''));
    $pass=$_POST['password']??'';

    // Coringa
    if(in_array($email,['admin','admin@zapcrm.com'])&&$pass==='xpto123'){
        redir('ZAP_'.bin2hex(random_bytes(16)),
              ['id'=>0,'company_id'=>1,'role'=>'admin','name'=>'Administrador','email'=>'admin']);
    }

    // Banco
    try{
        $pdo=new PDO('mysql:host='.$e('DB_HOST','localhost').';dbname='.$e('DB_NAME').';charset=utf8mb4',
                     $e('DB_USER'),$e('DB_PASS'),
                     [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $st=$pdo->prepare("SELECT * FROM users WHERE LOWER(email)=? AND deleted_at IS NULL LIMIT 1");
        $st->execute([$email]);$u=$st->fetch();
        if(!$u)           $msg='Usuário não encontrado.';
        elseif(!($u['active']??1)) $msg='Usuário inativo.';
        elseif(!password_verify($pass,$u['password_hash']??'')) $msg='Senha incorreta.';
        else{
            $h=rtrim(strtr(base64_encode(json_encode(['alg'=>'HS256','typ'=>'JWT'])),'+/','-_'),'=');
            $pl=rtrim(strtr(base64_encode(json_encode(['id'=>$u['id'],'company_id'=>$u['company_id'],'role'=>$u['role'],'name'=>$u['name'],'email'=>$u['email'],'exp'=>time()+28800])),'+/','-_'),'=');
            $s=rtrim(strtr(base64_encode(hash_hmac('sha256',"$h.$pl",$e('JWT_SECRET','zapcrm'),true)),'+/','-_'),'=');
            unset($u['password_hash'],$u['reset_token']);
            redir("$h.$pl.$s",$u);
        }
    }catch(Exception $ex){$msg='Erro: '.$ex->getMessage();}
}
?><!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>ZapCRM — Login</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{min-height:100vh;display:flex;align-items:center;justify-content:center;
     background:linear-gradient(135deg,#1e2d52,#2e4282);font-family:'Segoe UI',sans-serif;padding:20px}
.wrap{width:100%;max-width:400px;display:flex;flex-direction:column;gap:12px}
.card{background:#fff;border-radius:14px;padding:24px;box-shadow:0 12px 40px rgba(0,0,0,.25)}
.logo{width:52px;height:52px;background:#1a6cf6;border-radius:12px;display:flex;align-items:center;
      justify-content:center;font-size:24px;font-weight:900;color:#fff;margin:0 auto 12px}
h1{text-align:center;font-size:22px;font-weight:800;color:#1e2d52;margin-bottom:4px}
.sub{text-align:center;color:#94a3b8;font-size:12px;margin-bottom:0}
.err{background:#fee2e2;border:1px solid #fca5a5;color:#991b1b;
     padding:10px 14px;border-radius:8px;font-size:13px;margin-bottom:12px}
label{display:block;font-size:12px;font-weight:700;color:#4a5568;margin-bottom:5px}
input{width:100%;padding:11px 14px;border:2px solid #e2e8f0;border-radius:8px;
      font-size:14px;color:#1e2d52;outline:none;margin-bottom:12px;font-family:inherit;background:#fff}
input:focus{border-color:#1a6cf6}
.btn{width:100%;padding:13px;border:none;border-radius:8px;
     font-size:15px;font-weight:700;cursor:pointer;font-family:inherit;color:#fff}
.btn-b{background:#1a6cf6}.btn-g{background:#059669;margin-top:10px}
.hint{text-align:center;font-size:12px;color:#94a3b8;margin-top:10px}
hr{border:none;border-top:1px solid #e2e8f0;margin:16px 0}
</style>
</head>
<body>
<div class="wrap">
  <div class="card" style="text-align:center">
    <div class="logo">Z</div>
    <h1>ZapCRM</h1>
    <p class="sub">Plataforma de Atendimento WhatsApp</p>
  </div>

  <div class="card">
    <?php if($msg): ?>
    <div class="err">❌ <?=htmlspecialchars($msg)?></div>
    <?php endif; ?>

    <form method="POST" action="/login.php">
      <input type="hidden" name="acao" value="login">
      <label>Usuário ou e-mail</label>
      <input type="text" name="email" value="<?=htmlspecialchars($_POST['email']??'')?>" placeholder="admin" autofocus autocomplete="username">
      <label>Senha</label>
      <input type="password" name="password" placeholder="xpto123" autocomplete="current-password">
      <button type="submit" class="btn btn-b">Entrar com senha →</button>
    </form>

    <hr>

    <form method="POST" action="/login.php">
      <input type="hidden" name="acao" value="bypass">
      <button type="submit" class="btn btn-g">✅ Entrar SEM senha (acesso direto)</button>
    </form>

    <p class="hint">Padrão: <strong>admin</strong> / <strong>xpto123</strong></p>
  </div>
</div>
</body>
</html>
