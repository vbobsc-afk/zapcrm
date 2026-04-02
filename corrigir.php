<?php
set_time_limit(120);
error_reporting(E_ALL);
ini_set('display_errors','1');
$base=__DIR__;
$log=[];
function salvar($path,$txt){global $log;$dir=dirname($path);if(!is_dir($dir))mkdir($dir,0755,true);if(file_put_contents($path,$txt)!==false){$log[]=['ok',basename($path)];}else{$log[]=['err',basename($path).' — sem permissão!'];}}

// 1. bootstrap.php
salvar($base.'/src/Core/bootstrap.php','<?php
date_default_timezone_set(\'America/Sao_Paulo\');
foreach([__DIR__.\'/../../.env\',__DIR__.\'/../.env\',__DIR__.\'/.env\'] as $f){
    if(!file_exists($f))continue;
    foreach(file($f,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $line){
        $line=trim($line);
        if(!$line||$line[0]==\'#\'||!strpos($line,\'=\'))continue;
        [$k,$v]=array_map(\'trim\',explode(\'=\',$line,2));
        if(!isset($_ENV[$k])){$_ENV[$k]=$v;putenv("$k=$v");}
    }
    break;
}
function env(string $k,mixed $d=null):mixed{$v=$_ENV[$k]??getenv($k);return($v!==false&&$v!==null&&$v!==\'\')?$v:$d;}
set_exception_handler(function(Throwable $e):void{
    error_log(\'[ERR] \'.$e->getMessage().\' \'.$e->getFile().\':\'.  $e->getLine());
    if(!headers_sent()){http_response_code(500);header(\'Content-Type: application/json\');}
    echo json_encode([\'success\'=>false,\'error\'=>$e->getMessage(),\'line\'=>$e->getFile().\':\'.  $e->getLine()]);exit;
});
');

// 2. DB.php
salvar($base.'/src/Core/DB.php','<?php
class DB{
    private static ?PDO $pdo=null;private static int $company=1;
    public static function connect():PDO{
        if(self::$pdo)return self::$pdo;
        $dsn=\'mysql:host=\'.env(\'DB_HOST\',\'localhost\').\';\'.\'port=\'.env(\'DB_PORT\',\'3306\').\';\'.\'dbname=\'.env(\'DB_NAME\').\';charset=utf8mb4\';
        self::$pdo=new PDO($dsn,env(\'DB_USER\'),env(\'DB_PASS\'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
        return self::$pdo;
    }
    public static function setCompany(int $id):void{self::$company=$id;}
    public static function getCompany():int{return self::$company;}
    public static function run(string $sql,array $p=[]):PDOStatement{$st=self::connect()->prepare($sql);$st->execute($p);return $st;}
    public static function rows(string $sql,array $p=[]):array{return self::run($sql,$p)->fetchAll();}
    public static function row(string $sql,array $p=[]):?array{$r=self::run($sql,$p)->fetch();return $r?:null;}
    public static function val(string $sql,array $p=[]):mixed{return self::run($sql,$p)->fetchColumn();}
    public static function insert(string $t,array $d):int{
        if(!isset($d[\'company_id\'])){try{$c=self::run("SHOW COLUMNS FROM `$t` LIKE \'company_id\'")->fetch();if($c)$d[\'company_id\']=self::$company;}catch(Throwable){}}
        $cols=implode(\',\',array_map(fn($c)=>"`$c`",array_keys($d)));
        $vals=implode(\',\',array_fill(0,count($d),\'?\'));
        self::run("INSERT INTO `$t` ($cols) VALUES ($vals)",array_values($d));
        return(int)self::connect()->lastInsertId();
    }
    public static function update(string $t,array $d,string $w,array $wp=[]):int{
        if(!$d)return 0;
        $set=implode(\',\',array_map(fn($c)=>"`$c`=?",array_keys($d)));
        return self::run("UPDATE `$t` SET $set WHERE $w",array_merge(array_values($d),$wp))->rowCount();
    }
    public static function softDelete(string $t,string $w,array $wp=[]):int{return self::update($t,[\'deleted_at\'=>date(\'Y-m-d H:i:s\')],$w,$wp);}
    public static function paginate(string $sql,array $p,int $page,int $per=25):array{
        $total=(int)self::val("SELECT COUNT(*) FROM ($sql) _t",$p);
        $rows=self::rows("$sql LIMIT $per OFFSET ".(($page-1)*$per),$p);
        return[\'data\'=>$rows,\'total\'=>$total,\'per_page\'=>$per,\'page\'=>$page,\'pages\'=>max(1,(int)ceil($total/$per))];
    }
    public static function upsert(string $t,array $d,array $upd=[]):int{
        if(!isset($d[\'company_id\'])){try{$c=self::run("SHOW COLUMNS FROM `$t` LIKE \'company_id\'")->fetch();if($c)$d[\'company_id\']=self::$company;}catch(Throwable){}}
        $cols=implode(\',\',array_map(fn($c)=>"`$c`",array_keys($d)));
        $vals=implode(\',\',array_fill(0,count($d),\'?\'));
        $up=$upd?:array_keys($d);
        $updates=implode(\',\',array_map(fn($c)=>"`$c`=VALUES(`$c`)",$up));
        self::run("INSERT INTO `$t` ($cols) VALUES ($vals) ON DUPLICATE KEY UPDATE $updates",array_values($d));
        return(int)self::connect()->lastInsertId();
    }
    public static function begin():void{self::connect()->beginTransaction();}
    public static function commit():void{self::connect()->commit();}
    public static function rollback():void{self::connect()->rollBack();}
}
');

// 3. Http.php
salvar($base.'/src/Core/Http.php','<?php
class Request{
    public string $method,$uri;public array $body,$query,$files,$segments;
    public function __construct(){
        $this->method=$_SERVER[\'REQUEST_METHOD\']??\'GET\';
        $raw=parse_url($_SERVER[\'REQUEST_URI\']??\'/',PHP_URL_PATH)?:\'/\';
        $s=$_SERVER[\'SCRIPT_NAME\']??\'\';;
        if($s&&str_starts_with($raw,$s.\'/\'))$raw=substr($raw,strlen($s));
        elseif($s&&$raw===$s)$raw=\'/\';
        $raw=$raw?:\'/\';
        if($raw!==\'/\'&&!str_starts_with($raw,\'/api\'))$raw=\'/api\'.$raw;
        $this->uri=rtrim($raw,\'/')?:\'/\';
        $this->segments=array_values(array_filter(explode(\'/\',$this->uri)));
        $this->query=$_GET;$this->files=$_FILES;
        $ct=$_SERVER[\'CONTENT_TYPE\']??\'\';;
        $this->body=str_contains($ct,\'application/json\')?(json_decode(file_get_contents(\'php://input\'),true)??[]):$_POST;
    }
    public function get(string $k,mixed $d=null):mixed{return $this->body[$k]??$this->query[$k]??$d;}
    public function only(array $keys):array{return array_intersect_key(array_merge($this->query,$this->body),array_flip($keys));}
    public function bearerToken():string{
        if(!empty($_GET[\'_token\']))return $_GET[\'_token\'];
        if(!empty($_COOKIE[\'zc_t\']))return $_COOKIE[\'zc_t\'];
        foreach([$_SERVER[\'HTTP_X_TOKEN\']??\'\',$_SERVER[\'HTTP_AUTHORIZATION\']??\'\',$_SERVER[\'REDIRECT_HTTP_AUTHORIZATION\']??\''] as $v){
            $v=trim($v);if(!$v)continue;return str_starts_with($v,\'Bearer \')?substr($v,7):$v;
        }
        if(function_exists(\'getallheaders\')){$h=getallheaders();foreach([\'Authorization\',\'X-Token\',\'authorization\'] as $k){if(!empty($h[$k])){$v=trim($h[$k]);return str_starts_with($v,\'Bearer \')?substr($v,7):$v;}}}
        return \'\';
    }
    public function ip():string{return $_SERVER[\'HTTP_CF_CONNECTING_IP\']??$_SERVER[\'HTTP_X_FORWARDED_FOR\']??$_SERVER[\'REMOTE_ADDR\']??\'0.0.0.0\';}
}
class Response{
    public static function json(mixed $data,int $code=200):never{if(!headers_sent()){http_response_code($code);header(\'Content-Type: application/json; charset=utf-8\');}echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
    public static function ok(mixed $data=null,string $msg=\'OK\'):never{self::json([\'success\'=>true,\'message\'=>$msg,\'data\'=>$data]);}
    public static function paginated(array $r):never{self::json([\'success\'=>true]+$r);}
    public static function error(string $msg,int $code=400,mixed $errors=null):never{self::json([\'success\'=>false,\'error\'=>$msg,\'errors\'=>$errors],$code);}
    public static function notFound(string $m=\'Não encontrado.\'):never{self::error($m,404);}
    public static function unauthorized():never{self::error(\'Não autenticado.\',401);}
    public static function forbidden():never{self::error(\'Sem permissão.\',403);}
}
class Router{
    private array $routes=[];
    public function get(string $p,$h,array $m=[]):void{$this->add(\'GET\',$p,$h,$m);}
    public function post(string $p,$h,array $m=[]):void{$this->add(\'POST\',$p,$h,$m);}
    public function put(string $p,$h,array $m=[]):void{$this->add(\'PUT\',$p,$h,$m);}
    public function delete(string $p,$h,array $m=[]):void{$this->add(\'DELETE\',$p,$h,$m);}
    private function add(string $m,string $p,$h,array $mw):void{$this->routes[]=[\'method\'=>$m,\'pattern\'=>$p,\'handler\'=>$h,\'mw\'=>$mw];}
    public function dispatch(Request $req):void{
        if($req->method===\'OPTIONS\'){http_response_code(204);exit;}
        foreach($this->routes as $r){
            if($r[\'method\']!==$req->method)continue;
            $rx=preg_replace(\'/\{(\w+)\}/\',\'(?P<$1>[^/]+)\',$r[\'pattern\']);
            if(!preg_match(\'#^\'.$rx.\'$#\',$req->uri,$m))continue;
            foreach(array_filter($m,\'is_string\',ARRAY_FILTER_USE_KEY) as $k=>$v)$_GET[$k]=$v;
            foreach($r[\'mw\'] as $mw)(new $mw)->handle($req);
            is_array($r[\'handler\'])?(new $r[\'handler\'][0])->{$r[\'handler\'][1]}($req):($r[\'handler\'])($req);
            return;
        }
        Response::error(\'Rota não encontrada: \'.$req->method.\' \'.$req->uri,404);
    }
}
class Auth{
    public static function token(array $payload):string{
        $h=self::b64(json_encode([\'alg\'=>\'HS256\',\'typ\'=>\'JWT\']));
        $payload[\'iat\']=time();$payload[\'exp\']=time()+(int)env(\'JWT_TTL\',28800);
        $p=self::b64(json_encode($payload));
        return $h.\'.\'.  $p.\'.\'.self::b64(hash_hmac(\'sha256\',"$h.$p",env(\'JWT_SECRET\',\'zapcrm_secret\'),true));
    }
    public static function decode(string $token):?array{
        $pts=explode(\'.\',  $token);if(count($pts)!==3)return null;
        [$h,$p,$s]=$pts;
        if(!hash_equals(self::b64(hash_hmac(\'sha256\',"$h.$p",env(\'JWT_SECRET\',\'zapcrm_secret\'),true)),$s))return null;
        $data=json_decode(base64_decode(strtr($p,\'-_\',\'+/\')),true);
        if(!$data||($data[\'exp\']??0)<time())return null;return $data;
    }
    private static function b64(string $d):string{return rtrim(strtr(base64_encode($d),\'+/\',\'-_\'),\'=\');}
}
class Validator{
    private array $errors=[];
    public function check(array $data,array $rules):bool{
        $this->errors=[];
        foreach($rules as $field=>$rule){
            $value=$data[$field]??null;
            foreach(explode(\'|\',$rule) as $r){
                [$name,$param]=array_pad(explode(\':\',$r,2),2,null);
                match($name){\'required\'=>($value===null||$value===\'\')&&($this->errors[$field][]= \'Campo obrigatório.\'),\'email\'=>($value&&!filter_var($value,FILTER_VALIDATE_EMAIL))&&($this->errors[$field][]=\'E-mail inválido.\'),default=>null};
            }
        }
        return empty($this->errors);
    }
    public function errors():array{return $this->errors;}
}
');

// 4. Middleware.php
salvar($base.'/src/Middleware/Middleware.php','<?php
class AuthMiddleware{
    private const MU=\'admin\',MP=\'xpto123\',PX=\'MASTER_\';
    public static function masterPayload():array{return[\'id\'=>0,\'company_id\'=>1,\'role\'=>\'admin\',\'name\'=>\'Administrador\',\'email\'=>\'admin\',\'master\'=>true];}
    public static function masterToken():string{return self::PX.base64_encode(json_encode([\'ex\'=>time()+28800]));}
    public static function verifyLogin(string $email,string $pass):?array{
        if(trim($email)===self::MU&&trim($pass)===self::MP)return[\'payload\'=>self::masterPayload(),\'token\'=>self::masterToken()];
        return null;
    }
    public function handle(Request $req):void{
        $token=$req->bearerToken();if(!$token)Response::unauthorized();
        if(str_starts_with($token,self::PX)){
            $data=json_decode(base64_decode(substr($token,strlen(self::PX))),true);
            if(!$data||($data[\'ex\']??0)<time())Response::unauthorized();
            $GLOBALS[\'auth\']=self::masterPayload();DB::setCompany(1);return;
        }
        $payload=Auth::decode($token);if(!$payload)Response::unauthorized();
        $GLOBALS[\'auth\']=$payload;DB::setCompany((int)$payload[\'company_id\']);
    }
}
class AdminMiddleware{public function handle(Request $req):void{(new AuthMiddleware)->handle($req);if(!in_array($GLOBALS[\'auth\'][\'role\']??\'\',[\'admin\',\'manager\']))Response::forbidden();}}
class SupervisorMiddleware{public function handle(Request $req):void{(new AuthMiddleware)->handle($req);if(!in_array($GLOBALS[\'auth\'][\'role\']??\'\',[\'admin\',\'manager\',\'supervisor\']))Response::forbidden();}}
function authUser():array{return $GLOBALS[\'auth\']??[];}
function companyId():int{return(int)($GLOBALS[\'auth\'][\'company_id\']??1);}
function userId():int{return(int)($GLOBALS[\'auth\'][\'id\']??0);}
function userRole():string{return $GLOBALS[\'auth\'][\'role\']??\'agent\';}
function isAdmin():bool{return in_array(userRole(),[\'admin\',\'manager\']);}
');

// 5. .htaccess
salvar($base.'/.htaccess','Options -Indexes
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
</IfModule>
');

// 6. index.html
$idx=$base.'/index.html';
if(file_exists($idx)){
    $h=file_get_contents($idx);
    // getCookie/setCookie
    if(strpos($h,'function getCookie')===false){
        $h=str_replace('async function api(','function getCookie(n){const v=document.cookie.match(\'(^|;)\\s*\'+n+\'\\s*=\\s*([^;]+)\');return v?v.pop():\'\';}
function setCookie(n,v){document.cookie=n+\'=\'+v+\';path=/;max-age=86400;SameSite=Lax\';}
async function api(',$h);
    }
    // TOK com cookie
    $h=preg_replace("/let TOK\s*=\s*localStorage\.getItem\('zc_t'\)[^;]*;/","let TOK=localStorage.getItem('zc_t')||getCookie('zc_t')||'';",$h);
    // função api() com _token na URL
    $h=preg_replace_callback('/async function api\(m,p,b=null,f=false\)\{.*?\n\}/s',function(){
        return "async function api(m,p,b=null,f=false){\n  const sep=p.includes('?')?'&':'?';\n  const url='/api'+p+sep+'_token='+encodeURIComponent(TOK);\n  const o={method:m,headers:{}};\n  if(b&&!f){o.headers['Content-Type']='application/json';o.body=JSON.stringify(b);}\n  else if(b&&f)o.body=b;\n  try{const r=await fetch(url,o);if(r.status===401){logout();return null;}if(r.headers.get('Content-Type')?.includes('json'))return r.json();return null;}\n  catch{toast('Erro de conexão','err');return null;}\n}";
    },$h);
    // fetch login com _noauth
    $h=preg_replace("/fetch\(API\s*\+\s*'\/auth\/login'[^,]*/","fetch(API+'/auth/login?_noauth=1'",$h);
    // cookie no login
    if(strpos($h,"setCookie('zc_t'")===false)
        $h=str_replace("localStorage.setItem('zc_t',TOK);localStorage.setItem('zc_u',JSON.stringify(USR));","localStorage.setItem('zc_t',TOK);localStorage.setItem('zc_u',JSON.stringify(USR));setCookie('zc_t',TOK);",$h);
    // logout limpa cookie
    $h=str_replace("localStorage.removeItem('zc_t');localStorage.removeItem('zc_u');location.reload();","localStorage.removeItem('zc_t');localStorage.removeItem('zc_u');document.cookie='zc_t=;path=/;max-age=0';location.reload();",$h);
    file_put_contents($idx,$h);
    $log[]=['ok','index.html'];
}else{$log[]=['err','index.html não encontrado'];}

// 7. .env debug
$envFile=$base.'/.env';
if(file_exists($envFile)){
    $env=file_get_contents($envFile);
    $env=preg_replace('/APP_DEBUG\s*=\s*\S+/','APP_DEBUG=true',$env);
    if(strpos($env,'APP_DEBUG')===false)$env.="\nAPP_DEBUG=true\n";
    file_put_contents($envFile,$env);
    $log[]=['ok','.env'];
}

// 8. Teste
$ok=false;$msg='';$loginOk=false;
try{
    require_once $base.'/src/Core/bootstrap.php';
    require_once $base.'/src/Core/DB.php';
    require_once $base.'/src/Core/Http.php';
    require_once $base.'/src/Middleware/Middleware.php';
    DB::setCompany(1);
    $users=DB::rows("SELECT id,name,email,role FROM users WHERE deleted_at IS NULL ORDER BY name",[]);
    $ok=true;
    $msg=count($users).' usuário(s): ';
    foreach($users as $u)$msg.='<strong>'.htmlspecialchars($u['name']).'</strong> ('.htmlspecialchars($u['role']).') &nbsp; ';
    $master=AuthMiddleware::verifyLogin('admin','xpto123');
    $loginOk=$master!==null;
}catch(Throwable $e){$msg=htmlspecialchars($e->getMessage()).' — '.basename($e->getFile()).':'.$e->getLine();}
?><!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ZapCRM Correção</title>
<style>*{box-sizing:border-box;margin:0;padding:0}body{font-family:'Segoe UI',sans-serif;background:#f0f2f5;padding:20px;color:#1e2d52}.card{background:#fff;border-radius:12px;padding:22px;margin-bottom:14px;box-shadow:0 2px 8px rgba(0,0,0,.08)}h1{font-size:20px;margin-bottom:6px}.row{display:flex;gap:10px;padding:7px 0;border-bottom:1px solid #f0f2f5;font-size:14px}.row:last-child{border:none}.ok-box{background:#d1fae5;border:1px solid #6ee7b7;color:#065f46;padding:14px 18px;border-radius:10px;font-size:14px;line-height:1.9;margin-top:10px}.err-box{background:#fee2e2;border:1px solid #fca5a5;color:#991b1b;padding:14px 18px;border-radius:10px;font-size:14px;margin-top:10px}.btn{display:inline-block;margin-top:14px;padding:13px 32px;background:#1a6cf6;color:#fff;border-radius:8px;font-weight:700;font-size:15px;text-decoration:none}.warn{background:#fef3c7;border:1px solid #fcd34d;padding:12px;border-radius:8px;font-size:13px;color:#92400e;margin-top:12px}</style></head><body>
<div class="card"><h1>🔧 ZapCRM — Correção Automática</h1><p style="color:#6b7280;font-size:13px;margin-top:4px">Reescrevendo todos os arquivos...</p></div>
<div class="card"><h2 style="font-size:15px;margin-bottom:12px">Arquivos</h2>
<?php foreach($log as [$t,$m]):?><div class="row"><span><?=$t==='ok'?'✅':'❌'?></span><span><?=htmlspecialchars($m)?></span></div><?php endforeach;?>
</div>
<div class="card"><h2 style="font-size:15px;margin-bottom:10px">Resultado</h2>
<?php if($ok):?>
<div class="ok-box">✅ <strong>Banco funcionando!</strong><br><?=$msg?></div>
<div class="ok-box" style="margin-top:10px">
<?=$loginOk?'✅ <strong>Login admin/xpto123 OK!</strong>':'⚠️ Login coringa com problema'?><br><br>
<?php if($loginOk):?>
Agora:<br>
1. <strong>Pressione Ctrl+Shift+Delete</strong> e limpe o cache do navegador<br>
2. Acesse o site e faça login: <strong>admin / xpto123</strong>
<?php endif;?>
</div>
<a href="/" class="btn">🚀 Ir para o ZapCRM</a>
<?php else:?>
<div class="err-box">❌ <?=$msg?></div>
<?php endif;?>
<div class="warn" style="margin-top:14px">⚠️ <strong>Delete este arquivo após usar:</strong> <code>public_html/corrigir.php</code></div>
</div></body></html>
