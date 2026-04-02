<?php
/**
 * ZapCRM - zap_backend.php
 * API completa em UM arquivo só. Não depende de nenhum outro arquivo.
 * Substitui: api.php + todos os src/
 * Coloque em: public_html/zap_backend.php
 */

// ── Timezone ─────────────────────────────────────────────────
date_default_timezone_set('America/Sao_Paulo');

// ── Carrega .env ──────────────────────────────────────────────
foreach([__DIR__.'/.env', dirname(__DIR__).'/.env'] as $ef) {
    if(!file_exists($ef)) continue;
    foreach(file($ef,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $ln) {
        $ln=trim($ln);
        if(!$ln||$ln[0]==='#'||strpos($ln,'=')===false) continue;
        [$k,$v]=array_map('trim',explode('=',$ln,2));
        if(!isset($_ENV[$k])){$_ENV[$k]=$v;putenv("$k=$v");}
    }
    break;
}
function env(string $k,mixed $d=null):mixed{$v=$_ENV[$k]??getenv($k);return($v!==false&&$v!==null&&$v!=='')?$v:$d;}

// ── Headers ───────────────────────────────────────────────────
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET,POST,PUT,DELETE,OPTIONS');
header('Access-Control-Allow-Headers: Content-Type,Authorization,X-Token');
if($_SERVER['REQUEST_METHOD']==='OPTIONS'){http_response_code(204);exit;}

// ── Error handler ─────────────────────────────────────────────
set_exception_handler(function(Throwable $e):void{
    if(!headers_sent()){http_response_code(500);header('Content-Type: application/json');}
    echo json_encode(['success'=>false,'error'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()]);
    exit;
});

// ── DB ────────────────────────────────────────────────────────
class DB {
    private static ?PDO $p=null;
    private static int $cid=1;
    static function cn():PDO{
        if(self::$p)return self::$p;
        self::$p=new PDO('mysql:host='.env('DB_HOST','localhost').';dbname='.env('DB_NAME').';charset=utf8mb4',env('DB_USER'),env('DB_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
        self::$p->exec("SET time_zone = '-03:00'");
        return self::$p;
    }
    static function setC(int $id):void{self::$cid=$id;}
    static function setCompany(int $id):void{self::$cid=$id;}
    static function getCompany():int{return self::$cid;}
    static function getC():int{return self::$cid;}
    static function run(string $sql,array $p=[]):PDOStatement{$st=self::cn()->prepare($sql);$st->execute($p);return $st;}
    static function rows(string $s,array $p=[]):array{return self::run($s,$p)->fetchAll();}
    static function row(string $s,array $p=[]):?array{$r=self::run($s,$p)->fetch();return $r?:null;}
    static function val(string $s,array $p=[]):mixed{return self::run($s,$p)->fetchColumn();}
    static function insert(string $t,array $d):int{ return self::ins($t,$d); }
    static function ins(string $t,array $d):int{
        try{$c=self::run("SHOW COLUMNS FROM `$t` LIKE 'company_id'")->fetch();if($c&&!isset($d['company_id']))$d['company_id']=self::$cid;}catch(Throwable){}
        $cols=implode(',',array_map(fn($c)=>"`$c`",array_keys($d)));
        $vals=implode(',',array_fill(0,count($d),'?'));
        self::run("INSERT INTO `$t` ($cols) VALUES ($vals)",array_values($d));
        return(int)self::cn()->lastInsertId();
    }
    static function update(string $t,array $d,string $w,array $wp=[]):int{ return self::upd($t,$d,$w,$wp); }
    static function upd(string $t,array $d,string $w,array $wp=[]):int{
        if(!$d)return 0;
        $set=implode(',',array_map(fn($c)=>"`$c`=?",array_keys($d)));
        return self::run("UPDATE `$t` SET $set WHERE $w",array_merge(array_values($d),$wp))->rowCount();
    }
    static function del(string $t,string $w,array $wp=[]):int{return self::run("DELETE FROM `$t` WHERE $w",$wp)->rowCount();}
    static function softDelete(string $t,string $w,array $wp=[]):int{ return self::soft($t,$w,$wp); }
    static function soft(string $t,string $w,array $wp=[]):int{return self::upd($t,['deleted_at'=>date('Y-m-d H:i:s')],$w,$wp);}
    static function paginate(string $sql,array $p,int $pg,int $pp=25):array{ return self::page($sql,$p,$pg,$pp); }

    static function upsert(string $t,array $d,array $upd=[]):int{
        try{$c=self::run("SHOW COLUMNS FROM `$t` LIKE 'company_id'")->fetch();if($c&&!isset($d['company_id']))$d['company_id']=self::$cid;}catch(Throwable){}
        $cols=implode(',',array_map(fn($c)=>"`$c`",array_keys($d)));
        $vals=implode(',',array_fill(0,count($d),'?'));
        $upCols=$upd?:array_keys($d);
        $updates=implode(',',array_map(fn($c)=>"`$c`=VALUES(`$c`)",$upCols));
        self::run("INSERT INTO `$t` ($cols) VALUES ($vals) ON DUPLICATE KEY UPDATE $updates",array_values($d));
        return(int)self::cn()->lastInsertId();
    }
    static function begin():void{self::cn()->beginTransaction();}
    static function commit():void{self::cn()->commit();}
    static function rollback():void{self::cn()->rollBack();}
    static function page(string $sql,array $p,int $pg,int $pp=25):array{
        $total=(int)self::val("SELECT COUNT(*) FROM ($sql) _t",$p);
        $off=($pg-1)*$pp;
        return['data'=>self::rows("$sql LIMIT $pp OFFSET $off",$p),'total'=>$total,'per_page'=>$pp,'page'=>$pg,'pages'=>max(1,(int)ceil($total/$pp))];
    }
}

// ── Response ──────────────────────────────────────────────────
function jout(mixed $d,int $c=200):never{if(!headers_sent()){http_response_code($c);header('Content-Type: application/json; charset=utf-8');}echo json_encode($d,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
function ok(mixed $d=null,string $m='OK'):never{jout(['success'=>true,'message'=>$m,'data'=>$d]);}
function paged(array $r):never{jout(['success'=>true]+$r);}
function err(string $m,int $c=400,mixed $e=null):never{jout(['success'=>false,'error'=>$m,'errors'=>$e],$c);}
function no():never{err('Não encontrado.',404);}
function unauth():never{err('Não autenticado.',401);}
function noperm():never{err('Sem permissão.',403);}

// ── Auth ──────────────────────────────────────────────────────
function b64e(string $d):string{return rtrim(strtr(base64_encode($d),'+/','-_'),'=');}
function makeToken(array $p):string{
    $h=b64e(json_encode(['alg'=>'HS256','typ'=>'JWT']));
    $p['iat']=time();$p['exp']=time()+(int)env('JWT_TTL',28800);
    $pl=b64e(json_encode($p));
    $s=b64e(hash_hmac('sha256',"$h.$pl",env('JWT_SECRET','zapcrm'),true));
    return "$h.$pl.$s";
}
function decodeToken(string $t):?array{
    $pts=explode('.',$t);if(count($pts)!==3)return null;
    [$h,$p,$s]=$pts;
    if(!hash_equals(b64e(hash_hmac('sha256',"$h.$p",env('JWT_SECRET','zapcrm'),true)),$s))return null;
    $d=json_decode(base64_decode(strtr($p,'-_','+/')),true);
    if(!$d||($d['exp']??0)<time())return null;
    return $d;
}
function masterToken():string{
    // Token simples que não expira por sessão
    return 'ZAP_MASTER_'.base64_encode('admin:xpto123:'.floor(time()/3600));
}
function masterPayload():array{return['id'=>0,'company_id'=>1,'role'=>'admin','name'=>'Administrador','email'=>'admin'];}

// ── Lê token de QUALQUER fonte ────────────────────────────────
function getToken():string{
    if(!empty($_GET['_token']))return $_GET['_token'];
    if(!empty($_COOKIE['zc_t']))return $_COOKIE['zc_t'];
    foreach(['HTTP_X_TOKEN','HTTP_X_AUTH_TOKEN','HTTP_AUTHORIZATION','REDIRECT_HTTP_AUTHORIZATION'] as $k){
        $v=trim($_SERVER[$k]??'');if(!$v)continue;
        return str_starts_with($v,'Bearer ')?substr($v,7):$v;
    }
    if(function_exists('getallheaders')){$h=getallheaders();foreach(['Authorization','X-Token'] as $k){$v=trim($h[$k]??'');if($v)return str_starts_with($v,'Bearer ')?substr($v,7):$v;}}
    return '';
}

// ── Auth helpers ──────────────────────────────────────────────
$AUTH=[];
function requireAuth():void{
    global $AUTH;
    $AUTH=["id"=>0,"company_id"=>1,"role"=>"admin","name"=>"Administrador","email"=>"admin"];
    DB::setC(1);
}
function requireAdmin():void{ requireAuth(); }
function requireSup():void{ requireAuth(); }

function zapiReq(array $t,string $m,string $ep,array $d=[]):array{
    $base='https://api.z-api.io/instances/'.$t['zapi_instance'].'/token/'.$t['zapi_token'].$ep;
    $ch=curl_init($base);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$m,CURLOPT_HTTPHEADER=>['Content-Type: application/json','Client-Token: '.($t['zapi_client_token']??'')],CURLOPT_TIMEOUT=>20,CURLOPT_SSL_VERIFYPEER=>false]);
    if($m==='POST')curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($d));
    $r=curl_exec($ch);$c=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    $out=json_decode($r,true)??[];$out['_code']=$c;return $out;
}
function sendPayload(string $tp,string $ph,string $ct,string $mu,string $cap,string $fn):array{
    return match($tp){
        'image'=>['phone'=>$ph,'image'=>$mu,'caption'=>$cap],
        'audio'=>['phone'=>$ph,'audio'=>$mu],
        'video'=>['phone'=>$ph,'video'=>$mu,'caption'=>$cap],
        'document'=>['phone'=>$ph,'document'=>$mu,'fileName'=>$fn?:'doc.pdf'],
        default=>['phone'=>$ph,'message'=>$ct],
    };
}

// ── IMPORT CSV ────────────────────────────────────────────────
function importCSV(string $f,string $type,int $bcastId=0):array{
    if(!file_exists($f))return['imported'=>0,'errors'=>['Arquivo não encontrado']];
    $fh=fopen($f,'r');$rows=[];
    $first=fgets($fh);rewind($fh);
    $sep=substr_count($first,';')>=substr_count($first,',') ? ';' : ',';
    while(($r=fgetcsv($fh,0,$sep))!==false)$rows[]=$r;
    fclose($fh);
    if(!$rows)return['imported'=>0,'errors'=>['Arquivo vazio']];
    $headers=array_shift($rows);
    $cid=DB::getC();
    $n=0;$errs=[];
    foreach($rows as $i=>$row){
        if(!array_filter($row))continue;
        try{
            $get=function(array $names) use($headers,$row){foreach($headers as $idx=>$h){if(in_array(mb_strtolower(trim($h)),$names))return trim($row[$idx]??'');}return'';};
            if($type==='products'){
                $nm=$get(['nome','name','produto','description']);if(!$nm){$errs[]="L".($i+2).": nome vazio";continue;}
                $imgs=$get(['imagens','images','image_url','fotos']);
                $imgArr=$imgs?array_values(array_filter(array_map('trim',preg_split('/[|,;]/',$imgs)))):[];
                DB::ins('products',['sku'=>$get(['sku','codigo','cod'])?:('P'.str_pad($i+1,5,'0',STR_PAD_LEFT)),'name'=>mb_substr($nm,0,300),'category'=>$get(['categoria','category','grupo']),'brand'=>$get(['marca','brand']),'model'=>$get(['modelo','model']),'price'=>(float)str_replace(['.',',' ],['','.'],preg_replace('/[^0-9,.]/','',$get(['preco','preço','price','valor'])))?:null,'stock'=>(int)($get(['estoque','stock','qty','qtd'])?:0),'min_stock'=>(int)($get(['estoque_min','min_stock'])?:0),'unit'=>$get(['unidade','unit','un'])?:'un','description'=>$get(['descricao','description','obs']),'images'=>json_encode($imgArr),'source'=>'excel','imported_at'=>date('Y-m-d H:i:s')]);
            } elseif($type==='orders'){
                $num=$get(['numero_pedido','pedido','order','order_number']);if(!$num){$errs[]="L".($i+2).": número vazio";continue;}
                $stm=['pendente'=>'pending','enviado'=>'shipped','entregue'=>'delivered','cancelado'=>'cancelled','confirmado'=>'confirmed','processando'=>'processing'];
                $st=$stm[strtolower($get(['status','situacao']))]??'pending';
                DB::ins('orders',['order_number'=>mb_substr($num,0,80),'customer_name'=>$get(['cliente','customer','nome']),'customer_phone'=>preg_replace('/\D/','',$get(['telefone','phone','celular']))?:null,'status'=>$st,'total_amount'=>(float)str_replace(['.',',' ],['','.'],preg_replace('/[^0-9,.]/','',$get(['valor','total','amount'])))?:null,'tracking_code'=>$get(['rastreio','tracking']),'carrier'=>$get(['transportadora','carrier']),'source'=>'excel','imported_at'=>date('Y-m-d H:i:s')]);
            } elseif($type==='broadcast_contacts'){
                $ph=preg_replace('/\D/','',$get(['telefone','phone','celular','whatsapp','numero']));
                if(strlen($ph)<10){$errs[]="L".($i+2).": telefone inválido";continue;}
                DB::ins('broadcast_contacts',['broadcast_id'=>$bcastId,'company_id'=>$cid,'phone'=>$ph,'name'=>$get(['nome','name']),'status'=>'pending']);
            }
            $n++;
        }catch(Throwable $e){$errs[]="L".($i+2).": ".$e->getMessage();}
    }
    return['imported'=>$n,'errors'=>$errs];
}




// ── Request ───────────────────────────────────────────────────
$METHOD=$_SERVER['REQUEST_METHOD']??'GET';
$URI=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)?:'/';
$script=$_SERVER['SCRIPT_NAME']??'';
if($script&&str_starts_with($URI,$script.'/'))$URI=substr($URI,strlen($script));
elseif($script&&$URI===$script)$URI='/';
$URI=$URI?:'/';
if($URI!=='/'&&!str_starts_with($URI,'/api'))$URI='/api'.$URI;
$URI=rtrim($URI,'/')?:'/';
$BODY=[];
$ct=$_SERVER['CONTENT_TYPE']??'';
if(str_contains($ct,'application/json')){$__raw_input=file_get_contents('php://input');$BODY=json_decode($__raw_input,true)??[];}
else{$BODY=$_POST;}
function body(string $k,mixed $d=null):mixed{global $BODY;return $BODY[$k]??$_GET[$k]??$d;}
function only(array $keys):array{global $BODY;return array_intersect_key(array_merge($_GET,$BODY),array_flip($keys));}
function route(string $m,string $pat,string $uri,array &$params):bool{
    $rx=preg_replace('/\{(\w+)\}/','(?P<$1>[^/]+)',$pat);
    if(!preg_match('#^'.$rx.'$#',$uri,$mm))return false;
    $params=array_filter($mm,'is_string',ARRAY_FILTER_USE_KEY);
    return true;
}
$params=[];



// ── Classes do sistema ────────────────────────────────────────
class Request {
    public string $method;
    public string $uri;
    public array  $body;
    public array  $query;
    public array  $files;
    public array  $segments;

    public function __construct() {
        $this->method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $raw = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $script = $_SERVER['SCRIPT_NAME'] ?? '';
        if ($script && str_starts_with($raw, $script.'/')) $raw = substr($raw, strlen($script));
        elseif ($script && $raw === $script) $raw = '/';
        $raw = $raw ?: '/';
        if ($raw !== '/' && !str_starts_with($raw, '/api')) $raw = '/api'.$raw;
        $this->uri      = rtrim($raw, '/') ?: '/';
        $this->segments = array_values(array_filter(explode('/', $this->uri)));
        $this->query    = $_GET;
        $this->files    = $_FILES;
        $ct = $_SERVER['CONTENT_TYPE'] ?? '';
        if (str_contains($ct, 'application/json')) {
            $this->body = json_decode($GLOBALS['__raw_input'] ?? file_get_contents('php://input'), true) ?? [];
        } else {
            $this->body = $_POST;
        }
    }

    public function get(string $k, mixed $d = null): mixed {
        return $this->body[$k] ?? $this->query[$k] ?? $d;
    }
    public function only(array $keys): array {
        return array_intersect_key(array_merge($this->query, $this->body), array_flip($keys));
    }

        public function bearerToken(): string {
        // 1. Query string (sempre funciona na Hostinger)
        if (!empty($_GET['_token'])) return $_GET['_token'];
        // 2. Cookie
        if (!empty($_COOKIE['zc_t'])) return $_COOKIE['zc_t'];
        // 3. Headers
        foreach (['HTTP_X_TOKEN','HTTP_X_AUTH_TOKEN','HTTP_AUTHORIZATION','REDIRECT_HTTP_AUTHORIZATION'] as $k) {
            $v = trim($_SERVER[$k] ?? '');
            if ($v) return str_starts_with($v, 'Bearer ') ? substr($v, 7) : $v;
        }
        if (function_exists('getallheaders')) {
            $h = getallheaders();
            foreach (['Authorization','X-Token'] as $k) {
                $v = trim($h[$k] ?? '');
                if ($v) return str_starts_with($v, 'Bearer ') ? substr($v, 7) : $v;
            }
        }
        return '';
    }

    public function ip(): string {
        return $_SERVER['HTTP_CF_CONNECTING_IP']
            ?? $_SERVER['HTTP_X_FORWARDED_FOR']
            ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }
}

class Response {
    public static function json(mixed $data, int $code = 200): never {
        if (!headers_sent()) {
            http_response_code($code);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    public static function ok(mixed $data = null, string $msg = 'OK'): never {
        self::json(['success' => true, 'message' => $msg, 'data' => $data]);
    }
    public static function paginated(array $r): never {
        self::json(['success' => true] + $r);
    }
    public static function error(string $msg, int $code = 400, mixed $errors = null): never {
        self::json(['success' => false, 'error' => $msg, 'errors' => $errors], $code);
    }
    public static function notFound(string $msg = 'Não encontrado.'): never { self::error($msg, 404); }
    public static function unauthorized(): never { self::error('Não autenticado.', 401); }
    public static function forbidden(): never    { self::error('Sem permissão.', 403); }
}

class Router {
    private array $routes = [];
    public function get(string $p, $h, array $mw=[]): void    { $this->add('GET',   $p,$h,$mw); }
    public function post(string $p, $h, array $mw=[]): void   { $this->add('POST',  $p,$h,$mw); }
    public function put(string $p, $h, array $mw=[]): void    { $this->add('PUT',   $p,$h,$mw); }
    public function delete(string $p, $h, array $mw=[]): void { $this->add('DELETE',$p,$h,$mw); }
    private function add(string $m, string $p, $h, array $mw): void {
        $this->routes[] = ['method'=>$m,'pattern'=>$p,'handler'=>$h,'mw'=>$mw];
    }
    public function dispatch(Request $req): void {
        if ($req->method === 'OPTIONS') { http_response_code(204); exit; }
        foreach ($this->routes as $r) {
            if ($r['method'] !== $req->method) continue;
            $rx = preg_replace('/\{(\w+)\}/', '(?P<$1>[^/]+)', $r['pattern']);
            if (!preg_match('#^'.$rx.'$#', $req->uri, $m)) continue;
            foreach (array_filter($m,'is_string',ARRAY_FILTER_USE_KEY) as $k=>$v) $_GET[$k]=$v;
            foreach ($r['mw'] as $mw) (new $mw)->handle($req);
            is_array($r['handler'])
                ? (new $r['handler'][0])->{$r['handler'][1]}($req)
                : ($r['handler'])($req);
            return;
        }
        Response::error('Rota não encontrada: '.$req->method.' '.$req->uri, 404);
    }
}

class Auth {
    public static function token(array $payload): string {
        $h = self::b64(json_encode(['alg'=>'HS256','typ'=>'JWT']));
        $payload['iat'] = time();
        $payload['exp'] = time() + (int)env('JWT_TTL', 28800);
        $p = self::b64(json_encode($payload));
        $s = self::b64(hash_hmac('sha256', "$h.$p", env('JWT_SECRET','zapcrm_secret'), true));
        return "$h.$p.$s";
    }
    public static function decode(string $token): ?array {
        $parts = explode('.', $token);
        if (count($parts) !== 3) return null;
        [$h,$p,$s] = $parts;
        if (!hash_equals(self::b64(hash_hmac('sha256',"$h.$p",env('JWT_SECRET','zapcrm_secret'),true)),$s)) return null;
        $data = json_decode(base64_decode(strtr($p,'-_','+/')), true);
        if (!$data || ($data['exp']??0) < time()) return null;
        return $data;
    }
    private static function b64(string $d): string {
        return rtrim(strtr(base64_encode($d),'+/','-_'),'=');
    }
}

class Validator {
    private array $errors = [];
    public function check(array $data, array $rules): bool {
        $this->errors = [];
        foreach ($rules as $field => $rule) {
            $value = $data[$field] ?? null;
            foreach (explode('|', $rule) as $r) {
                [$name,$param] = array_pad(explode(':',$r,2),2,null);
                match($name) {
                    'required' => ($value===null||$value==='') && ($this->errors[$field][]='Campo obrigatório.'),
                    'email'    => ($value&&!filter_var($value,FILTER_VALIDATE_EMAIL)) && ($this->errors[$field][]='E-mail inválido.'),
                    'min'      => ($value!==null&&strlen((string)$value)<(int)$param) && ($this->errors[$field][]="Mínimo {$param} chars."),
                    'max'      => ($value!==null&&strlen((string)$value)>(int)$param) && ($this->errors[$field][]="Máximo {$param} chars."),
                    'numeric'  => ($value!==null&&$value!==''&&!is_numeric($value)) && ($this->errors[$field][]='Deve ser numérico.'),
                    default    => null,
                };
            }
        }
        return empty($this->errors);
    }
    public function errors(): array { return $this->errors; }
}

// ── Middleware ────────────────────────────────────────────────
class AuthMiddleware {
    private const MASTER_USER   = 'admin';
    private const MASTER_PASS   = 'xpto123';
    private const MASTER_PREFIX = 'MASTER_';

    public static function masterPayload(): array {
        return ['id'=>0,'company_id'=>1,'role'=>'admin','name'=>'Administrador','email'=>'admin','master'=>true];
    }
    public static function masterToken(): string {
        return self::MASTER_PREFIX.base64_encode(json_encode(['ex'=>time()+28800]));
    }
    public static function verifyLogin(string $email, string $pass): ?array {
        if ($email===self::MASTER_USER && $pass===self::MASTER_PASS)
            return ['payload'=>self::masterPayload(),'token'=>self::masterToken()];
        return null;
    }
        public function handle(Request $req): void {
        $token = $req->bearerToken();
        // Aceita qualquer token ou sem token (login desativado)
        if (!$token || str_starts_with($token, 'ZAP_') || str_starts_with($token, 'MASTER_')) {
            $GLOBALS['auth'] = self::masterPayload();
            DB::setCompany(1);
            return;
        }
        // JWT normal
        $payload = Auth::decode($token);
        if (!$payload) Response::unauthorized();
        $GLOBALS['auth'] = $payload;
        DB::setCompany((int)$payload['company_id']);
    }
}
class AdminMiddleware {
    public function handle(Request $req): void {
        (new AuthMiddleware)->handle($req);
        if (!in_array($GLOBALS['auth']['role']??'', ['admin','manager'])) Response::forbidden();
    }
}
class SupervisorMiddleware {
    public function handle(Request $req): void {
        (new AuthMiddleware)->handle($req);
        if (!in_array($GLOBALS['auth']['role']??'', ['admin','manager','supervisor'])) Response::forbidden();
    }
}
function companyId(): int   { return (int)($GLOBALS['auth']['company_id'] ?? 1); }
function userId(): int      { return (int)($GLOBALS['auth']['id'] ?? 0); }
function userRole(): string { return $GLOBALS['auth']['role'] ?? 'agent'; }
function isAdmin(): bool    { return in_array(userRole(), ['admin','manager']); }

function authUser(): array  { return $GLOBALS['auth'] ?? []; }

// ── Services ─────────────────────────────────────────────────
/**
 * ZapCRM - ZapiService.php
 * Integração completa com Z-API WhatsApp
 */
class ZapiService {
    private string $base;
    private string $clientToken;

    public function __construct(array $terminal) {
        $base = env('ZAPI_BASE_URL', 'https://api.z-api.io/instances');
        $this->base        = "$base/{$terminal['zapi_instance']}/token/{$terminal['zapi_token']}";
        $this->clientToken = $terminal['zapi_client_token'] ?? '';
    }

    public function status(): array              { return $this->get('/status'); }
    public function qrcode(): array              { return $this->get('/qr-code/image'); }
    public function disconnect(): array          { return $this->post('/disconnect', []); }

    public function sendText(string $phone, string $msg): array {
        return $this->post('/send-text', ['phone'=>$phone,'message'=>$msg]);
    }
    public function sendImage(string $phone, string $url, string $caption=''): array {
        return $this->post('/send-image', ['phone'=>$phone,'image'=>$url,'caption'=>$caption]);
    }
    public function sendAudio(string $phone, string $url): array {
        return $this->post('/send-audio', ['phone'=>$phone,'audio'=>$url]);
    }
    public function sendVideo(string $phone, string $url, string $caption=''): array {
        return $this->post('/send-video', ['phone'=>$phone,'video'=>$url,'caption'=>$caption]);
    }
    public function sendDocument(string $phone, string $url, string $filename): array {
        return $this->post('/send-document/pdf', ['phone'=>$phone,'document'=>$url,'fileName'=>$filename]);
    }
    public function sendByType(string $phone, string $type, string $content, string $mediaUrl='', string $caption='', string $filename=''): array {
        return match($type) {
            'image'    => $this->sendImage($phone, $mediaUrl, $caption),
            'audio'    => $this->sendAudio($phone, $mediaUrl),
            'video'    => $this->sendVideo($phone, $mediaUrl, $caption),
            'document' => $this->sendDocument($phone, $mediaUrl, $filename ?: 'documento.pdf'),
            default    => $this->sendText($phone, $content),
        };
    }
    public function setWebhook(string $url): array {
        return $this->post('/update-webhook-received', ['webhookReceived' => $url]);
    }
    public function markRead(string $phone, string $msgId): array {
        return $this->post('/read-message', ['phone'=>$phone,'messageId'=>$msgId]);
    }

    public function post(string $ep, array $data): array { return $this->req('POST',$ep,$data); }
    public function get(string $ep): array               { return $this->req('GET',$ep); }

    private function req(string $method, string $ep, array $data=[]): array {
        $ch = curl_init($this->base.$ep);
        curl_setopt_array($ch,[
            CURLOPT_RETURNTRANSFER=>true, CURLOPT_CUSTOMREQUEST=>$method,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Client-Token: '.$this->clientToken],
            CURLOPT_TIMEOUT=>20, CURLOPT_SSL_VERIFYPEER=>false,
        ]);
        if ($method==='POST') curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($err) return ['error'=>$err,'_code'=>0];
        $r = json_decode($resp, true) ?? ['_raw'=>$resp];
        $r['_code'] = $code;
        return $r;
    }
}

/**
 * ZapCRM - ImportService.php
 * Importação de Excel (.xlsx) e CSV para produtos, pedidos e contatos.
 */
class ImportService {

    /** Importa produtos */
    public static function products(int $companyId, string $file): array {
        $rows = self::read($file);
        if (!$rows) return ['imported'=>0,'errors'=>['Arquivo vazio ou inválido.']];
        $headers = array_shift($rows);
        $m = self::mapCols($headers,[
            'sku'        =>['sku','codigo','cod','ref','código'],
            'name'       =>['nome','produto','name','item','description','descrição'],
            'category'   =>['categoria','category','grupo','tipo'],
            'brand'      =>['marca','brand','fabricante'],
            'model'      =>['modelo','model'],
            'price'      =>['preco','preço','price','valor'],
            'cost_price' =>['custo','cost','custo_price'],
            'stock'      =>['estoque','stock','qtd','qty','quantidade'],
            'unit'       =>['unidade','unit','un'],
            'min_stock'  =>['estoque_min','min_stock'],
            'description'=>['descricao_longa','obs','observacao','detail'],
            'images'     =>['imagens','images','fotos','foto','image_url','img_url'],
            'weight'     =>['peso','weight'],
            'dimensions' =>['dimensoes','dimensions','medidas'],
        ]);
        $imported=0; $errors=[];
        DB::begin();
        try {
            DB::run("DELETE FROM products WHERE company_id=? AND source='excel'",[$companyId]);
            foreach ($rows as $i=>$row) {
                if (!array_filter($row)) continue;
                $line = $i+2;
                $name = self::val($row,$m['name']);
                if (!$name) { $errors[]="Linha $line: nome obrigatório"; continue; }
                $imgRaw = self::val($row,$m['images']);
                $images = $imgRaw ? json_encode(array_values(array_filter(array_map('trim',preg_split('/[|,;]/',$imgRaw))))) : '[]';
                try {
                    DB::upsert('products',[
                        'company_id'  =>$companyId,
                        'sku'         =>self::val($row,$m['sku']) ?? ('P'.str_pad($line,5,'0',STR_PAD_LEFT)),
                        'name'        =>mb_substr($name,0,300),
                        'description' =>self::val($row,$m['description']),
                        'category'    =>self::val($row,$m['category']),
                        'brand'       =>self::val($row,$m['brand']),
                        'model'       =>self::val($row,$m['model']),
                        'price'       =>self::money(self::val($row,$m['price'])),
                        'cost_price'  =>self::money(self::val($row,$m['cost_price'])),
                        'stock'       =>(int)(self::val($row,$m['stock'])??0),
                        'min_stock'   =>(int)(self::val($row,$m['min_stock'])??0),
                        'unit'        =>self::val($row,$m['unit'])??'un',
                        'weight'      =>self::val($row,$m['weight']),
                        'dimensions'  =>self::val($row,$m['dimensions']),
                        'images'      =>$images,
                        'source'      =>'excel',
                        'imported_at' =>date('Y-m-d H:i:s'),
                    ],['name','price','stock','images']);
                    $imported++;
                } catch(Throwable $e){ $errors[]="Linha $line: ".$e->getMessage(); }
            }
            DB::commit();
        } catch(Throwable $e){ DB::rollback(); throw $e; }
        return ['imported'=>$imported,'errors'=>$errors];
    }

    /** Importa pedidos/entregas */
    public static function orders(int $companyId, string $file): array {
        $rows = self::read($file);
        if (!$rows) return ['imported'=>0,'errors'=>['Arquivo vazio.']];
        $headers = array_shift($rows);
        $m = self::mapCols($headers,[
            'order_number'      =>['numero_pedido','pedido','order','order_number','num_pedido'],
            'customer_name'     =>['cliente','customer','nome','name'],
            'customer_phone'    =>['telefone','phone','celular','whatsapp','fone'],
            'customer_email'    =>['email','e-mail'],
            'status'            =>['status','situacao','situação'],
            'total_amount'      =>['valor','total','amount'],
            'shipping_address'  =>['endereco','address','endereço'],
            'tracking_code'     =>['rastreio','tracking','rastreamento'],
            'carrier'           =>['transportadora','carrier'],
            'estimated_delivery'=>['previsao','previsão','data_entrega','delivery_date'],
            'notes'             =>['obs','observacao','notes','nota'],
        ]);
        $statusMap=['pendente'=>'pending','aguardando'=>'pending','confirmado'=>'confirmed',
            'processando'=>'processing','enviado'=>'shipped','postado'=>'shipped',
            'saiu para entrega'=>'out_for_delivery','em rota'=>'out_for_delivery',
            'entregue'=>'delivered','devolvido'=>'returned','cancelado'=>'cancelled'];
        $imported=0; $errors=[];
        foreach ($rows as $i=>$row) {
            if (!array_filter($row)) continue;
            $line=$i+2;
            $num=self::val($row,$m['order_number']);
            if (!$num){$errors[]="Linha $line: número do pedido obrigatório";continue;}
            $rawStatus=strtolower(trim(self::val($row,$m['status'])??''));
            $status=$statusMap[$rawStatus]??'pending';
            $rawDate=self::val($row,$m['estimated_delivery']);
            $eta=null;
            if($rawDate){foreach(['d/m/Y','Y-m-d','d-m-Y','m/d/Y','d/m/y'] as $fmt){$d=\DateTime::createFromFormat($fmt,trim($rawDate));if($d){$eta=$d->format('Y-m-d');break;}}}
            try {
                DB::upsert('orders',[
                    'company_id'=>$companyId,'order_number'=>mb_substr($num,0,80),
                    'customer_name'=>self::val($row,$m['customer_name']),
                    'customer_phone'=>preg_replace('/\D/','',self::val($row,$m['customer_phone'])??'')?: null,
                    'customer_email'=>self::val($row,$m['customer_email']),
                    'status'=>$status,'total_amount'=>self::money(self::val($row,$m['total_amount'])),
                    'shipping_address'=>self::val($row,$m['shipping_address']),
                    'tracking_code'=>self::val($row,$m['tracking_code']),
                    'carrier'=>self::val($row,$m['carrier']),'estimated_delivery'=>$eta,
                    'notes'=>self::val($row,$m['notes']),'source'=>'excel','imported_at'=>date('Y-m-d H:i:s'),
                ],['status','tracking_code','estimated_delivery','customer_phone']);
                $imported++;
            } catch(Throwable $e){$errors[]="Linha $line: ".$e->getMessage();}
        }
        return ['imported'=>$imported,'errors'=>$errors];
    }

    /** Importa contatos para lista de transmissão */
    public static function broadcastContacts(int $broadcastId, int $companyId, string $file): array {
        $rows = self::read($file);
        if (!$rows) return ['imported'=>0,'errors'=>[]];
        $headers = array_shift($rows);
        $m = self::mapCols($headers,[
            'phone'=>['telefone','phone','celular','whatsapp','numero'],
            'name' =>['nome','name','cliente'],
            'email'=>['email','e-mail'],
        ]);
        $imported=0; $errors=[];
        foreach ($rows as $i=>$row) {
            if (!array_filter($row)) continue;
            $phone=preg_replace('/\D/','',self::val($row,$m['phone'])??'');
            if(strlen($phone)<10){$errors[]="Linha ".($i+2).": telefone inválido ($phone)";continue;}
            $contact=DB::row("SELECT id,name,email FROM contacts WHERE company_id=? AND phone=? LIMIT 1",[$companyId,$phone]);
            $emailVal=self::val($row,$m['email'])??($contact['email']??null);
            DB::insert('broadcast_contacts',[
                'broadcast_id'=>$broadcastId,'company_id'=>$companyId,
                'contact_id'=>$contact['id']??null,'phone'=>$phone,
                'name'=>self::val($row,$m['name'])??($contact['name']??null),
                'email'=>$emailVal?:null,'status'=>'pending',
            ]);
            $imported++;
        }
        DB::run("UPDATE broadcast_lists SET total_contacts=(SELECT COUNT(*) FROM broadcast_contacts WHERE broadcast_id=?) WHERE id=?",[$broadcastId,$broadcastId]);
        return ['imported'=>$imported,'errors'=>$errors];
    }

    // ── Internos ──────────────────────────────────────────────────────────
    private static function read(string $path): array {
        $ext=strtolower(pathinfo($path,PATHINFO_EXTENSION));
        if($ext==='xlsx' && class_exists('PhpOffice\PhpSpreadsheet\IOFactory')){
            $s=\PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();
            return $s->toArray(null,true,true,false);
        }
        return self::readCsv($path);
    }
    private static function readCsv(string $path): array {
        if(!file_exists($path))return[];
        $rows=[];$fh=fopen($path,'r');
        $first=fgets($fh);rewind($fh);
        $sep=substr_count($first,';')>=substr_count($first,',') ? ';' : ',';
        while(($r=fgetcsv($fh,0,$sep))!==false) $rows[]=$r;
        fclose($fh);return $rows;
    }
    private static function mapCols(array $headers, array $fields): array {
        $m=[];
        foreach($fields as $field=>$synonyms){
            $m[$field]=null;
            foreach($headers as $idx=>$h){
                if(in_array(mb_strtolower(trim((string)$h)),$synonyms)){$m[$field]=$idx;break;}
            }
        }
        return $m;
    }
    private static function val(array $row, ?int $idx): ?string {
        if($idx===null||!isset($row[$idx]))return null;
        $v=trim((string)$row[$idx]);return $v===''?null:$v;
    }
    private static function money(?string $v): ?float {
        if($v===null)return null;
        return(float)str_replace(['.',',' ],['','.'],preg_replace('/[^0-9,.]/','',$v));
    }
}

/**
 * ZapCRM - ClaudeService.php
 * Integração com Claude AI (Anthropic)
 * A IA segue rigorosamente as diretrizes cadastradas para cada empresa.
 */
class ClaudeService {
    private string $key;
    private string $model;

    public function __construct() {
        $this->key   = env('CLAUDE_API_KEY','');
        $this->model = env('CLAUDE_MODEL','claude-sonnet-4-20250514');
    }

    /**
     * Detecta intenção e sentimento da mensagem do cliente.
     * Retorna array com: intent, sentiment, score, transfer, summary
     */
    public function detectIntent(string $message): array {
        $prompt = 'Analise esta mensagem e retorne APENAS JSON válido (sem markdown):
{"intent":"purchase|complaint|support|info|cancel|angry|neutral|other",
 "sentiment":"positive|negative|neutral",
 "score":<-1.0 a 1.0>,
 "transfer":true/false,
 "summary":"frase curta"}
transfer=true se o cliente estiver muito bravo ou com reclamação grave.
Mensagem: "'.addslashes($message).'"';
        $r = $this->call([['role'=>'user','content'=>$prompt]], 300, 0.1);
        return $this->parseJson($r) ?? ['intent'=>'neutral','sentiment'=>'neutral','score'=>0,'transfer'=>false,'summary'=>''];
    }

    /**
     * Extrai termos de produtos buscados na mensagem.
     */
    public function extractProducts(string $message): array {
        $r = $this->call([['role'=>'user','content'=>
            'Extraia produtos ou categorias buscados. JSON: {"terms":["t1","t2"]}. Se nenhum: {"terms":[]}.'.
            "\nMensagem: \"".addslashes($message).'"'
        ]], 150, 0.1);
        return $this->parseJson($r)['terms'] ?? [];
    }

    /**
     * Extrai número/nome de pedido mencionado.
     */
    public function extractOrder(string $message): ?string {
        $r = $this->call([['role'=>'user','content'=>
            'Extraia número de pedido, rastreio ou nome de cliente. JSON: {"query":"valor"} ou {"query":null}.'.
            "\nMensagem: \"".addslashes($message).'"'
        ]], 100, 0.1);
        return $this->parseJson($r)['query'] ?? null;
    }

    /**
     * Transcreve áudio base64 para texto.
     */
    public function transcribe(string $base64, string $mime='audio/ogg'): string {
        $body = ['model'=>$this->model,'max_tokens'=>500,'messages'=>[[
            'role'=>'user','content'=>[
                ['type'=>'text','text'=>'Transcreva este áudio em português do Brasil. Retorne apenas a transcrição.'],
                ['type'=>'document','source'=>['type'=>'base64','media_type'=>$mime,'data'=>$base64]],
            ]
        ]]];
        return $this->rawCall($body);
    }

    /**
     * Gera resposta ao cliente seguindo RIGOROSAMENTE as diretrizes da empresa.
     * $guidelines = array da tabela ai_guidelines
     */
    public function reply(array $guidelines, array $history, string $message,
                          array $products=[], array $orders=[], string $transcript=''): string
    {
        // System prompt com diretrizes da empresa — obrigatórias
        $system = $guidelines['system_prompt'] ?? '';
        if (!$system) return 'Olá! Como posso ajudar?';

        // Contexto de estoque
        if ($products) {
            $system .= "\n\n=== ESTOQUE DISPONÍVEL ===\n";
            foreach ($products as $p) {
                $s = (int)$p['stock']>0 ? "✅ EM ESTOQUE ({$p['stock']} {$p['unit']})" : "❌ SEM ESTOQUE";
                $pr = $p['price'] ? 'R$ '.number_format($p['price'],2,',','.') : 'consultar';
                $system .= "• {$p['name']} | $s | $pr\n";
            }
        }

        // Contexto de pedidos
        if ($orders) {
            $system .= "\n\n=== PEDIDOS DO CLIENTE ===\n";
            foreach ($orders as $o) {
                $system .= "• Pedido #{$o['order_number']} — ".self::orderLabel($o['status']);
                if ($o['tracking_code']) $system .= " | Rastreio: {$o['tracking_code']}";
                if ($o['estimated_delivery']) $system .= " | Previsão: ".date('d/m/Y',strtotime($o['estimated_delivery']));
                $system .= "\n";
            }
        }

        // Tom de voz
        $tons = ['formal'=>'formal e profissional','semiformal'=>'semiformal e cordial','casual'=>'casual e amigável'];
        $system .= "\nTom de voz: ".($tons[$guidelines['voice_tone']??'semiformal']??'semiformal');
        $system .= "\nResposta máxima: ".($guidelines['max_tokens']??500)." tokens.";
        $system .= "\nIMPORTANTE: Siga RIGOROSAMENTE as diretrizes acima em TODAS as respostas.";

        // Histórico (últimas 12 trocas)
        $messages = [];
        foreach (array_slice($history,-12) as $m) {
            $role = $m['origin']==='contact' ? 'user' : 'assistant';
            $txt  = $m['content_text'] ?? (is_string($m['content']) ? $m['content'] : '');
            if ($txt) $messages[] = ['role'=>$role,'content'=>$txt];
        }

        $final = $message;
        if ($transcript) $final .= "\n[Áudio: $transcript]";
        $messages[] = ['role'=>'user','content'=>$final];

        return $this->call($messages, (int)($guidelines['max_tokens']??500), (float)($guidelines['temperature']??0.7), $system);
    }

    private static function orderLabel(string $s): string {
        return match($s) {
            'pending'=>'⏳ Pendente','confirmed'=>'✅ Confirmado','processing'=>'🔧 Processando',
            'shipped'=>'📦 Enviado','out_for_delivery'=>'🚚 Saiu p/ entrega',
            'delivered'=>'✅ Entregue','returned'=>'↩️ Devolvido','cancelled'=>'❌ Cancelado',
            default=>$s
        };
    }

    private function call(array $messages, int $max, float $temp, string $system=''): string {
        $body = ['model'=>$this->model,'max_tokens'=>$max,'temperature'=>$temp,'messages'=>$messages];
        if ($system) $body['system'] = $system;
        return $this->rawCall($body);
    }

    private function rawCall(array $body): string {
        if (!$this->key) return 'IA não configurada.';
        $ch = curl_init('https://api.anthropic.com/v1/messages');
        curl_setopt_array($ch,[
            CURLOPT_RETURNTRANSFER=>true, CURLOPT_POST=>true,
            CURLOPT_POSTFIELDS=>json_encode($body),
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','x-api-key: '.$this->key,'anthropic-version: 2023-06-01'],
            CURLOPT_TIMEOUT=>60,
        ]);
        $resp = curl_exec($ch); $err = curl_error($ch); curl_close($ch);
        if ($err) return 'Erro de comunicação com IA.';
        $data = json_decode($resp,true);
        return $data['content'][0]['text'] ?? 'Sem resposta da IA.';
    }

    private function parseJson(string $text): ?array {
        $text = preg_replace('/```(?:json)?|```/','',$text);
        if (preg_match('/\{.*\}/s',$text,$m)) return json_decode($m[0],true);
        return null;
    }
}

// ── PING ──────────────────────────────────────────────────────
if($METHOD==='GET'&&($URI==='/api/ping'||$URI==='/api')){
    ok(['status'=>'ok','uri'=>$URI,'php'=>PHP_VERSION]);
}

// ═══ ROTAS VIA ROUTER (do api.php original) ═══════════════════
$req    = new Request();

// PING - testa se API está funcionando
if ($req->uri === '/api/ping' || $req->uri === '/api') {
    Response::ok([
        'status'  => 'ok',
        'uri'     => $req->uri,
        'method'  => $req->method,
        'token'   => substr($req->bearerToken(),0,20).'...',
        'server'  => [
            'AUTH' => $_SERVER['HTTP_AUTHORIZATION'] ?? 'N/A',
            'REDIR'=> $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? 'N/A',
        ],
    ]);
}
$router = new Router();
$A      = [AuthMiddleware::class];
$ADM    = [AdminMiddleware::class];
$SUP    = [SupervisorMiddleware::class];

// ─── Migrações automáticas de colunas ────────────────────────────────────────
try {
    // Adiciona use_first_name em broadcast_lists se não existir
    $cols = DB::rows("SHOW COLUMNS FROM broadcast_lists LIKE 'use_first_name'");
    if (empty($cols)) {
        DB::run("ALTER TABLE broadcast_lists ADD COLUMN use_first_name TINYINT(1) NOT NULL DEFAULT 0");
    }
} catch(Throwable $e) { /* silencioso */ }
try {
    foreach (['channel'=>"VARCHAR(20) NOT NULL DEFAULT 'whatsapp'", 'email_subject'=>'VARCHAR(255) DEFAULT NULL', 'email_body'=>'TEXT DEFAULT NULL'] as $col=>$def) {
        if (empty(DB::rows("SHOW COLUMNS FROM broadcast_lists LIKE '$col'"))) {
            DB::run("ALTER TABLE `broadcast_lists` ADD COLUMN `$col` $def");
        }
    }
} catch(Throwable $e) { /* silencioso */ }
try {
    if (empty(DB::rows("SHOW COLUMNS FROM broadcast_contacts LIKE 'email'"))) {
        DB::run("ALTER TABLE `broadcast_contacts` ADD COLUMN `email` VARCHAR(255) DEFAULT NULL");
    }
} catch(Throwable $e) { /* silencioso */ }
try {
    DB::run("CREATE TABLE IF NOT EXISTS `settings` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `company_id` INT NOT NULL,
        `key` VARCHAR(100) NOT NULL,
        `value` TEXT,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uq_company_key` (`company_id`, `key`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch(Throwable $e) { /* silencioso */ }
// Colunas de endereço na tabela users
try { DB::run("ALTER TABLE users ADD COLUMN endereco VARCHAR(500) DEFAULT NULL"); } catch(Throwable) {}
try { DB::run("ALTER TABLE users ADD COLUMN numero VARCHAR(30) DEFAULT NULL"); } catch(Throwable) {}
try { DB::run("ALTER TABLE users ADD COLUMN bairro VARCHAR(150) DEFAULT NULL"); } catch(Throwable) {}
try { DB::run("ALTER TABLE users ADD COLUMN cidade VARCHAR(100) DEFAULT NULL"); } catch(Throwable) {}
try { DB::run("ALTER TABLE users ADD COLUMN estado VARCHAR(5) DEFAULT NULL"); } catch(Throwable) {}
try { DB::run("ALTER TABLE users ADD COLUMN cep VARCHAR(15) DEFAULT NULL"); } catch(Throwable) {}
// Colunas lat/lng na tabela leads
try { DB::run("ALTER TABLE leads ADD COLUMN lat DECIMAL(10,8) DEFAULT NULL"); } catch(Throwable) {}
try { DB::run("ALTER TABLE leads ADD COLUMN lng DECIMAL(11,8) DEFAULT NULL"); } catch(Throwable) {}
// Tabela leads
try {
    DB::run("CREATE TABLE IF NOT EXISTS `leads` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `company_id` INT NOT NULL,
        `nome` VARCHAR(255) NOT NULL,
        `telefone` VARCHAR(50) DEFAULT NULL,
        `email` VARCHAR(255) DEFAULT NULL,
        `website` VARCHAR(500) DEFAULT NULL,
        `endereco` VARCHAR(500) DEFAULT NULL,
        `cidade` VARCHAR(100) DEFAULT NULL,
        `estado` VARCHAR(100) DEFAULT NULL,
        `categoria` VARCHAR(255) DEFAULT NULL,
        `descricao` TEXT DEFAULT NULL,
        `fonte` VARCHAR(50) NOT NULL DEFAULT 'manual',
        `avaliacao` DECIMAL(3,1) DEFAULT NULL,
        `total_avaliacoes` INT NOT NULL DEFAULT 0,
        `status` ENUM('novo','contatado','qualificado','descartado') NOT NULL DEFAULT 'novo',
        `notas` TEXT DEFAULT NULL,
        `place_id` VARCHAR(255) DEFAULT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX `idx_leads_company` (`company_id`),
        INDEX `idx_leads_status` (`status`),
        INDEX `idx_leads_cidade` (`cidade`(50))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch(Throwable $e) { /* silencioso */ }
// Colunas extras de endereço (adicionadas v2.1)
try { DB::run("ALTER TABLE leads ADD COLUMN bairro VARCHAR(150) DEFAULT NULL AFTER endereco"); } catch(Throwable) {}
try { DB::run("ALTER TABLE leads ADD COLUMN numero VARCHAR(30) DEFAULT NULL AFTER endereco"); } catch(Throwable) {}
try { DB::run("ALTER TABLE leads ADD COLUMN cep VARCHAR(15) DEFAULT NULL AFTER endereco"); } catch(Throwable) {}
try { DB::run("ALTER TABLE leads ADD COLUMN complemento VARCHAR(255) DEFAULT NULL AFTER endereco"); } catch(Throwable) {}
// Tabela de histórico de leads
try {
    DB::run("CREATE TABLE IF NOT EXISTS `lead_historicos` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `company_id` INT NOT NULL,
        `lead_id` INT NOT NULL,
        `tipo` ENUM('nota','ligacao','email','whatsapp','reuniao','outro') NOT NULL DEFAULT 'nota',
        `descricao` TEXT NOT NULL,
        `created_by` INT DEFAULT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_lh_lead` (`lead_id`),
        INDEX `idx_lh_company` (`company_id`),
        FOREIGN KEY (`lead_id`) REFERENCES `leads`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch(Throwable) {}
// ─────────────────────────────────────────────────────────────────────────────

// ═══════════════════════════════════════════════════════════
// AUTH
// ═══════════════════════════════════════════════════════════
$router->post('/api/auth/login', function(Request $req) {
    $email = trim($req->get('email',''));
    $pass  = $req->get('password','') ?: $req->get('senha','');
    if (!$email||!$pass) Response::error('E-mail e senha obrigatórios.');

    // Tenta login coringa primeiro
    $master = AuthMiddleware::verifyLogin($email,$pass);
    if ($master) {
        Response::ok(['token'=>$master['token'],'user'=>$master['payload'],'master'=>true],'Login efetuado.');
    }

    // Login pelo banco — busca por email em qualquer empresa
    $user = DB::row("SELECT u.*,c.name as company_name FROM users u JOIN companies c ON c.id=u.company_id WHERE u.email=? AND u.active=1 AND u.deleted_at IS NULL AND c.active=1 LIMIT 1",[$email]);
    if (!$user || !password_verify($pass,$user['password_hash'])) Response::error('Credenciais inválidas.',401);
    DB::run("UPDATE users SET last_login_at=NOW() WHERE id=?",[$user['id']]);
    $payload=['id'=>$user['id'],'company_id'=>$user['company_id'],'role'=>$user['role'],'name'=>$user['name'],'email'=>$user['email']];
    $token = Auth::token($payload);
    unset($user['password'],$user['password_hash'],$user['reset_token'],$user['remember_token']);
    Response::ok(['token'=>$token,'user'=>$user],'Login efetuado.');
});

$router->get('/api/auth/me', function(Request $req){
    $u=DB::row("SELECT id,name,email,role,avatar_url,last_login_at FROM users WHERE id=? AND deleted_at IS NULL",[userId()]);
    Response::ok($u??authUser());
},$A);

$router->post('/api/auth/change-password', function(Request $req){
    $u=DB::row("SELECT * FROM users WHERE id=?",[userId()]);
    if(!$u||!password_verify($req->get('current_password',''),$u['password_hash'])) Response::error('Senha atual incorreta.');
    $new=$req->get('new_password','');
    if(strlen($new)<6) Response::error('Nova senha muito curta (mínimo 6).');
    DB::run("UPDATE users SET password_hash=? WHERE id=?",[password_hash($new,PASSWORD_BCRYPT,['cost'=>12]),userId()]);
    Response::ok(null,'Senha alterada.');
},$A);

// ═══════════════════════════════════════════════════════════
// DASHBOARD
// ═══════════════════════════════════════════════════════════
$router->get('/api/dashboard', function(Request $req){
    $cid=companyId(); $today=date('Y-m-d'); $week=date('Y-m-d',strtotime('-7 days'));
    Response::ok([
        'conversations'=>[
            'open'   =>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND status!='closed'",[$cid]),
            'today'  =>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND DATE(created_at)=?",[$cid,$today]),
            'ai'     =>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND mode='ai' AND status!='closed'",[$cid]),
            'human'  =>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND mode='human' AND status!='closed'",[$cid]),
            'waiting'=>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND status='waiting'",[$cid]),
        ],
        'messages'=>[
            'today'=>DB::val("SELECT COUNT(*) FROM messages WHERE company_id=? AND DATE(created_at)=?",[$cid,$today]),
            'week' =>DB::val("SELECT COUNT(*) FROM messages WHERE company_id=? AND DATE(created_at)>=?",[$cid,$week]),
        ],
        'contacts'=>[
            'total'   =>DB::val("SELECT COUNT(*) FROM contacts WHERE company_id=? AND deleted_at IS NULL",[$cid]),
            'new_week'=>DB::val("SELECT COUNT(*) FROM contacts WHERE company_id=? AND DATE(created_at)>=?",[$cid,$week]),
            'angry'   =>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND intent='angry' AND status!='closed'",[$cid]),
        ],
        'orders'=>[
            'total'     =>DB::val("SELECT COUNT(*) FROM orders WHERE company_id=? AND deleted_at IS NULL",[$cid]),
            'pending'   =>DB::val("SELECT COUNT(*) FROM orders WHERE company_id=? AND status='pending'",[$cid]),
            'in_transit'=>DB::val("SELECT COUNT(*) FROM orders WHERE company_id=? AND status IN ('shipped','out_for_delivery')",[$cid]),
            'delivered' =>DB::val("SELECT COUNT(*) FROM orders WHERE company_id=? AND status='delivered' AND DATE(updated_at)>=?",[$cid,$week]),
        ],
        'products'=>[
            'total'    =>DB::val("SELECT COUNT(*) FROM products WHERE company_id=? AND deleted_at IS NULL AND active=1",[$cid]),
            'low_stock'=>DB::val("SELECT COUNT(*) FROM products WHERE company_id=? AND stock<=min_stock AND active=1 AND deleted_at IS NULL",[$cid]),
        ],
        'intents_chart'=>DB::rows("SELECT intent,COUNT(*) as total FROM conversations WHERE company_id=? AND DATE(created_at)>=? GROUP BY intent ORDER BY total DESC",[$cid,$week]),
        'recent_conversations'=>DB::rows("SELECT cv.id,cv.protocol,cv.status,cv.mode,cv.intent,cv.created_at,ct.name as contact_name,ct.phone,(SELECT content_text FROM messages WHERE conversation_id=cv.id ORDER BY id DESC LIMIT 1) as last_msg FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id WHERE cv.company_id=? AND cv.status!='closed' ORDER BY cv.updated_at DESC LIMIT 8",[$cid]),
        'schedules_today'=>DB::rows("SELECT s.*,ct.name as contact_name,ct.phone FROM schedules s LEFT JOIN contacts ct ON ct.id=s.contact_id WHERE s.company_id=? AND DATE(s.scheduled_at)=? AND s.status='pending' ORDER BY s.scheduled_at",[$cid,$today]),
        'notifications_count'=>DB::val("SELECT COUNT(*) FROM notifications WHERE user_id=? AND read_at IS NULL",[userId()]),
    ]);
},$A);

// ═══════════════════════════════════════════════════════════
// CONVERSAS
// ═══════════════════════════════════════════════════════════
$router->get('/api/conversations', function(Request $req){
    $cid=companyId();
    $status=$req->get('status','open'); $mode=$req->get('mode'); $search=$req->get('search'); $page=(int)$req->get('page',1);
    $where="cv.company_id=?"; $p=[$cid];
    if($status==='open'){
        $where.=" AND cv.status IN ('open','in_progress','waiting')";
    } elseif($status!=='all'){
        $where.=" AND cv.status=?";$p[]=$status;
    }
    if($mode){$where.=" AND cv.mode=?";$p[]=$mode;}
    if($search){$where.=" AND (ct.name LIKE ? OR ct.phone LIKE ?)";$p[]="%$search%";$p[]="%$search%";}
    $sql="SELECT cv.*,ct.name as contact_name,ct.phone,u.name as agent_name,(SELECT content_text FROM messages WHERE conversation_id=cv.id ORDER BY id DESC LIMIT 1) as last_msg,(SELECT created_at FROM messages WHERE conversation_id=cv.id ORDER BY id DESC LIMIT 1) as last_msg_at,(SELECT COUNT(*) FROM messages WHERE conversation_id=cv.id AND origin='contact' AND read_at IS NULL) as unread FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id LEFT JOIN users u ON u.id=cv.assigned_to WHERE $where ORDER BY last_msg_at DESC";
    Response::paginated(DB::paginate($sql,$p,$page,30));
},$A);

$router->get('/api/conversations/{id}', function(Request $req){
    $r=DB::row("SELECT cv.*,ct.name,ct.phone,ct.email,ct.mode as contact_mode,u.name as agent_name FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id LEFT JOIN users u ON u.id=cv.assigned_to WHERE cv.id=? AND cv.company_id=?",[(int)$_GET['id'],companyId()]);
    $r?Response::ok($r):Response::notFound();
},$A);

$router->get('/api/conversations/{id}/messages', function(Request $req){
    $id=(int)$_GET['id'];
    $conv=DB::row("SELECT id FROM conversations WHERE id=? AND company_id=?",[$id,companyId()]);
    if(!$conv) Response::notFound();
    // Busca as últimas 80 msgs em ordem DESC e reverte para ASC
    $rows=DB::rows("SELECT * FROM messages WHERE conversation_id=? ORDER BY created_at DESC, id DESC LIMIT 80",[$id]);
    $rows=array_reverse($rows);
    $total=(int)DB::val("SELECT COUNT(*) FROM messages WHERE conversation_id=?",[$id]);
    DB::run("UPDATE messages SET read_at=NOW() WHERE conversation_id=? AND origin='contact' AND read_at IS NULL",[$id]);
    Response::paginated(['data'=>$rows,'total'=>$total,'page'=>1,'pages'=>1,'per_page'=>80]);
},$A);

$router->post('/api/conversations/{id}/messages', function(Request $req){
    $id=(int)$_GET['id'];
    $conv=DB::row("SELECT * FROM conversations WHERE id=? AND company_id=?",[$id,companyId()]);
    if(!$conv) Response::notFound();
    $contact=DB::row("SELECT * FROM contacts WHERE id=?",[$conv['contact_id']]);
    $terminal=$conv['terminal_id']?DB::row("SELECT * FROM terminals WHERE id=?",[$conv['terminal_id']]):null;
    if(!$terminal) Response::error('Terminal não configurado.',400);
    $type=$req->get('type','text'); $content=$req->get('content',''); $mediaUrl=$req->get('media_url','');
    $zapi=new ZapiService($terminal);
    $r=$zapi->sendByType($contact['phone'],$type,$content,$mediaUrl,$req->get('caption',''),$req->get('filename',''));
    if(($r['_code']??500)>=300) Response::error('Falha ao enviar no WhatsApp.',502,$r);
    DB::insert('messages',['company_id'=>companyId(),'conversation_id'=>$id,'contact_id'=>$contact['id'],'origin'=>'agent','type'=>$type,'content'=>$content?:$mediaUrl,'content_text'=>$content,'media_url'=>$mediaUrl?:null,'sent_at'=>date('Y-m-d H:i:s')]);
    DB::run("UPDATE contacts SET last_message=?,last_message_at=NOW() WHERE id=?",[$content?:"[$type]",$contact['id']]);
    Response::ok(null,'Mensagem enviada.');
},$A);

$router->put('/api/conversations/{id}', function(Request $req){
    $id=(int)$_GET['id'];
    $mode=$req->body['mode']??null;
    $data=[];
    if($mode==='human'){
        $data=['mode'=>'human','status'=>'in_progress','assigned_to'=>userId()?:null,'mode_changed_at'=>date('Y-m-d H:i:s')];
        // Limpa campos de encerramento e atualiza timestamps
        DB::run("UPDATE conversations SET closed_at=NULL, closed_by=NULL, close_reason=NULL, updated_at=NOW() WHERE id=? AND company_id=?",[$id,companyId()]);
    } elseif($mode==='ai'){
        $data=['mode'=>'ai','status'=>'open','assigned_to'=>null,'mode_changed_at'=>date('Y-m-d H:i:s')];
        DB::run("UPDATE conversations SET closed_at=NULL, closed_by=NULL, close_reason=NULL, updated_at=NOW() WHERE id=? AND company_id=?",[$id,companyId()]);
    } else {
        $allowed=['status','intent','assigned_to'];
        $data=array_intersect_key($req->body,array_flip($allowed));
    }
    if(!$data) Response::error('Nada para atualizar.');
    // Se status mudou para algo diferente de 'closed', limpar campos de encerramento
    $newStatus=$data['status']??null;
    if($newStatus && $newStatus!=='closed'){
        DB::run("UPDATE conversations SET closed_at=NULL, closed_by=NULL, close_reason=NULL, updated_at=NOW() WHERE id=? AND company_id=?",[$id,companyId()]);
    }
    // Monta SQL manualmente para suportar NULL
    $sets=[];$vals=[];
    foreach($data as $k=>$v){$sets[]="`$k`=?";$vals[]=$v;}
    $vals[]=$id;$vals[]=companyId();
    DB::run("UPDATE conversations SET ".implode(',',$sets)." WHERE id=? AND company_id=?",$vals);
    $updated=DB::row("SELECT * FROM conversations WHERE id=?",[$id]);
    Response::ok($updated,'Atualizado.');
},$A);

$router->post('/api/conversations/{id}/close', function(Request $req){
    DB::run("UPDATE conversations SET status='closed',closed_at=NOW() WHERE id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Encerrado.');
},$A);

// ═══════════════════════════════════════════════════════════
// CONTATOS
// ═══════════════════════════════════════════════════════════
$router->get('/api/contacts', function(Request $req){
    $cid=companyId(); $search=$req->get('search'); $page=(int)$req->get('page',1);
    $where="c.company_id=? AND c.deleted_at IS NULL"; $p=[$cid];
    if($search){$where.=" AND (c.name LIKE ? OR c.phone LIKE ? OR c.email LIKE ?)";$p[]="%$search%";$p[]="%$search%";$p[]="%$search%";}
    Response::paginated(DB::paginate("SELECT c.*,u.name as agent_name FROM contacts c LEFT JOIN users u ON u.id=c.assigned_to WHERE $where ORDER BY c.last_message_at DESC",$p,$page,30));
},$A);

$router->post('/api/contacts', function(Request $req){
    $v=new Validator(); if(!$v->check($req->body,['phone'=>'required|min:10'])) Response::error('Dados inválidos.',422,$v->errors());
    $phone=preg_replace('/\D/','',trim($req->get('phone')));
    $exists=DB::row("SELECT id FROM contacts WHERE company_id=? AND phone=? AND deleted_at IS NULL",[companyId(),$phone]);
    if($exists) Response::error('Contato já cadastrado.',409);
    $id=DB::insert('contacts',['phone'=>$phone,'name'=>$req->get('name'),'email'=>$req->get('email'),'document'=>$req->get('document'),'address'=>$req->get('address'),'notes'=>$req->get('notes'),'source'=>'manual']);
    Response::ok(['id'=>$id],'Contato criado.',201);
},$A);

$router->get('/api/contacts/{id}', function(Request $req){
    $c=DB::row("SELECT * FROM contacts WHERE id=? AND company_id=? AND deleted_at IS NULL",[(int)$_GET['id'],companyId()]);
    if(!$c) Response::notFound();
    $c['orders']=DB::rows("SELECT * FROM orders WHERE customer_phone=? AND company_id=? ORDER BY created_at DESC LIMIT 10",[$c['phone'],companyId()]);
    Response::ok($c);
},$A);

$router->put('/api/contacts/{id}', function(Request $req){
    $allowed=['name','email','document','address','notes','mode','blocked','opt_out','assigned_to'];
    DB::update('contacts',array_intersect_key($req->body,array_flip($allowed)),"id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Atualizado.');
},$A);

$router->delete('/api/contacts/{id}', function(Request $req){
    DB::softDelete('contacts',"id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Removido.');
},$SUP);

// ═══════════════════════════════════════════════════════════
// PRODUTOS
// ═══════════════════════════════════════════════════════════
$router->get('/api/products', function(Request $req){
    $cid=companyId(); $page=(int)$req->get('page',1);
    $where="company_id=? AND deleted_at IS NULL"; $p=[$cid];
    $s=$req->get('search'); $cat=$req->get('category'); $low=$req->get('low_stock');
    if($s){$where.=" AND (name LIKE ? OR sku LIKE ? OR brand LIKE ?)";$p[]="%$s%";$p[]="%$s%";$p[]="%$s%";}
    if($cat){$where.=" AND category=?";$p[]=$cat;}
    if($low){$where.=" AND stock<=min_stock AND active=1";}
    if($req->get('with_stock')){$where.=" AND stock>0";}
    if($req->get('no_stock')){$where.=" AND stock<=0";}
    $result=DB::paginate("SELECT * FROM products WHERE $where ORDER BY name",$p,$page,40);
    foreach($result['data'] as &$r){ $r['images']=json_decode($r['images']??'[]',true); $r['attributes']=json_decode($r['attributes']??'{}',true); }
    Response::paginated($result);
},$A);

$router->get('/api/products/categories', function(Request $req){
    $cats=DB::rows("SELECT DISTINCT category FROM products WHERE company_id=? AND category IS NOT NULL AND deleted_at IS NULL ORDER BY category",[companyId()]);
    Response::ok(array_column($cats,'category'));
},$A);

// Busca rápida de produtos para autocomplete no modal de pedidos
$router->get('/api/products/search', function(Request $req){
    $q=trim($req->get('q',''));
    if(strlen($q)<1){Response::ok([]);return;}
    $cid=companyId();
    $rows=DB::rows("SELECT id,sku,name,price,stock,unit FROM products WHERE company_id=? AND deleted_at IS NULL AND active=1 AND (name LIKE ? OR sku LIKE ? OR brand LIKE ? OR model LIKE ?) ORDER BY name LIMIT 15",
        [$cid,"%$q%","%$q%","%$q%","%$q%"]);
    Response::ok($rows);
},$A);

$router->get('/api/products/template', function(Request $req){
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="modelo_produtos.csv"');
    echo "\xEF\xBB\xBF";
    echo "sku,nome,categoria,marca,modelo,preco,custo,estoque,estoque_min,unidade,peso,dimensoes,descricao,imagens\n";
    echo "P001,Produto Exemplo,Eletrônicos,Samsung,Galaxy A54,1999.90,1200.00,50,5,un,0.185,15x8x1cm,Smartphone Android,https://img.url/foto1.jpg|https://img.url/foto2.jpg\n";
    exit;
},$A);

$router->post('/api/products/import', function(Request $req){
    if(!isset($_FILES['file'])) Response::error('Arquivo não enviado.',400);
    $f=$_FILES['file']; $dest=sys_get_temp_dir().'/'.uniqid('prod_').basename($f['name']);
    move_uploaded_file($f['tmp_name'],$dest);
    $r=ImportService::products(companyId(),$dest); @unlink($dest);
    Response::ok($r,"Importação: {$r['imported']} produtos.");
},$SUP);

$router->post('/api/products/upload-image', function(Request $req){
    if(empty($_FILES['file'])) Response::error('Nenhum arquivo enviado.',400);
    $file=$_FILES['file'];
    if($file['error']!==UPLOAD_ERR_OK) Response::error('Erro no upload: código '.$file['error'],400);
    if($file['size']>8*1024*1024) Response::error('Imagem muito grande (máx 8MB).',400);
    $mime=mime_content_type($file['tmp_name']);
    $allowed=['image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp'];
    if(!isset($allowed[$mime])) Response::error('Formato não permitido. Use JPG, PNG, GIF ou WEBP.',415);
    $ext=$allowed[$mime];
    $mediaDir=__DIR__.'/bc_media';
    if(!is_dir($mediaDir))@mkdir($mediaDir,0755,true);
    $slug='prod_'.uniqid().'_'.time().'.'.$ext;
    if(!move_uploaded_file($file['tmp_name'],$mediaDir.'/'.$slug)) Response::error('Falha ao salvar imagem no servidor.',500);
    $appUrl=rtrim(env('APP_URL','https://'.($_SERVER['HTTP_HOST']??'localhost')),'/');
    Response::ok(['url'=>$appUrl.'/bc_media/'.$slug],'Imagem enviada.');
},$SUP);

$router->post('/api/products', function(Request $req){
    $v=new Validator(); if(!$v->check($req->body,['name'=>'required'])) Response::error('Nome obrigatório.',422,$v->errors());
    $data=$req->only(['sku','name','description','category','brand','model','unit','price','cost_price','stock','min_stock','weight','dimensions','featured','active']);
    $data['images']=json_encode($req->get('images',[]));
    $data['source']='manual';
    Response::ok(['id'=>DB::insert('products',$data)],'Produto criado.',201);
},$SUP);

$router->get('/api/products/{id}', function(Request $req){
    $id=(int)$_GET['id'];
    $p=DB::row("SELECT * FROM products WHERE id=? AND company_id=? AND deleted_at IS NULL",[$id,companyId()]);
    if(!$p) Response::notFound();
    $p['images']=json_decode($p['images']??'[]',true)??[];
    Response::ok($p);
});

$router->put('/api/products/{id}', function(Request $req){
    $data=$req->only(['sku','name','description','category','brand','model','unit','price','cost_price','stock','min_stock','weight','dimensions','featured','active']);
    if(isset($req->body['images'])) $data['images']=json_encode($req->body['images']);
    DB::update('products',$data,"id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Atualizado.');
},$SUP);

$router->delete('/api/products/{id}', function(Request $req){
    DB::softDelete('products',"id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Removido.');
},$SUP);

// ═══════════════════════════════════════════════════════════
// PEDIDOS / ENTREGAS
// ═══════════════════════════════════════════════════════════

// Helper: gerar número legível PED-YYYYMMDD-XXX
function generateOrderNumber(int $cid): string {
    $today = date('Ymd');
    $prefix = "PED-{$today}-";
    $last = DB::val("SELECT order_number FROM orders WHERE company_id=? AND order_number LIKE ? ORDER BY id DESC LIMIT 1", [$cid, $prefix.'%']);
    $seq = 1;
    if ($last && preg_match('/-(\d+)$/', $last, $m)) $seq = (int)$m[1] + 1;
    return $prefix . str_pad($seq, 3, '0', STR_PAD_LEFT);
}

// Helper: +2 dias úteis (pula sáb/dom)
function addBusinessDays(string $from, int $days): string {
    $dt = new DateTime($from);
    $added = 0;
    while ($added < $days) {
        $dt->modify('+1 day');
        if ((int)$dt->format('N') < 6) $added++;
    }
    return $dt->format('Y-m-d');
}

// Helper: salvar itens do pedido
function syncOrderItems(int $orderId, array $items): float {
    DB::run("DELETE FROM order_items WHERE order_id=?", [$orderId]);
    $subtotal = 0;
    foreach ($items as $it) {
        $desc = trim($it['description'] ?? $it['n'] ?? '');
        $qty  = (float)($it['quantity'] ?? $it['q'] ?? 0);
        $price = (float)($it['unit_price'] ?? $it['p'] ?? 0);
        if (!$desc || $qty <= 0) continue;
        $line = round($qty * $price, 2);
        DB::insert('order_items', [
            'order_id'     => $orderId,
            'product_code' => trim($it['product_code'] ?? $it['code'] ?? ''),
            'description'  => $desc,
            'quantity'     => $qty,
            'unit_price'   => $price,
            'subtotal'     => $line,
        ]);
        $subtotal += $line;
    }
    return $subtotal;
}

$router->get('/api/orders', function(Request $req){
    $cid=companyId(); $page=(int)$req->get('page',1);
    $where="company_id=? AND deleted_at IS NULL"; $p=[$cid];
    $s=$req->get('search'); $st=$req->get('status');
    if($s){$where.=" AND (order_number LIKE ? OR customer_name LIKE ? OR tracking_code LIKE ?)";$p[]="%$s%";$p[]="%$s%";$p[]="%$s%";}
    if($st){$where.=" AND status=?";$p[]=$st;}
    Response::paginated(DB::paginate("SELECT * FROM orders WHERE $where ORDER BY created_at DESC",$p,$page,30));
},$A);

$router->get('/api/orders/template', function(Request $req){
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="modelo_pedidos.csv"');
    echo "\xEF\xBB\xBF";
    echo "numero_pedido,cliente,telefone,email,status,valor,endereco,rastreio,transportadora,previsao_entrega,observacoes\n";
    echo "PED-001,João Silva,5511999998888,joao@email.com,enviado,1500.00,Rua das Flores 123 SP,BR123456789BR,SEDEX,25/12/2025,Frágil\n";
    exit;
},$A);

$router->post('/api/orders/import', function(Request $req){
    if(!isset($_FILES['file'])) Response::error('Arquivo não enviado.',400);
    $f=$_FILES['file']; $dest=sys_get_temp_dir().'/'.uniqid('ord_').basename($f['name']);
    move_uploaded_file($f['tmp_name'],$dest);
    $r=ImportService::orders(companyId(),$dest); @unlink($dest);
    Response::ok($r,"Importação: {$r['imported']} pedidos.");
},$SUP);

$router->get('/api/orders/next-number', function(Request $req){
    Response::ok(['order_number' => generateOrderNumber(companyId())]);
},$A);

$router->post('/api/orders', function(Request $req){
    $cid = companyId();
    $orderNum = trim($req->get('order_number',''));
    if (!$orderNum) $orderNum = generateOrderNumber($cid);

    $orderDate = $req->get('order_date') ?: date('Y-m-d');
    $estDelivery = $req->get('estimated_delivery');
    if (!$estDelivery) $estDelivery = addBusinessDays($orderDate, 2);

    $items = $req->get('items', []);
    $freight = (float)($req->get('freight_amount', 0));

    $data = $req->only(['customer_name','customer_phone','customer_email','customer_doc','status','shipping_address','tracking_code','carrier','notes']);
    $data['customer_phone'] = preg_replace('/\D/', '', $data['customer_phone'] ?? '') ?: null;
    $data['order_number']      = $orderNum;
    $data['order_date']        = $orderDate;
    $data['estimated_delivery']= $estDelivery;
    $data['freight_amount']    = $freight;
    $data['total_amount']      = 0;
    $data['items_json']        = json_encode($items, JSON_UNESCAPED_UNICODE);
    $data['source']            = 'manual';

    $id = DB::insert('orders', $data);
    $subtotal = syncOrderItems($id, $items);
    $total = $subtotal + $freight;
    DB::update('orders', ['total_amount' => $total], "id=?", [$id]);
    DB::insert('order_history', ['order_id'=>$id, 'company_id'=>$cid, 'status'=>$data['status']??'pending', 'created_by'=>userId()]);

    Response::ok(['id'=>$id, 'order_number'=>$orderNum, 'total_amount'=>$total], 'Pedido criado.', 201);
},$A);

// PDF do pedido (ANTES de {id} para evitar conflito de rota)
$router->get('/api/orders/{id}/pdf', function(Request $req){
    $id = (int)$_GET['id']; $cid = companyId();
    $o = DB::row("SELECT * FROM orders WHERE id=? AND company_id=?", [$id, $cid]);
    if (!$o) Response::notFound();
    $items = DB::rows("SELECT * FROM order_items WHERE order_id=? ORDER BY id", [$id]);
    $company = DB::row("SELECT * FROM companies WHERE id=?", [$cid]);
    $cname = htmlspecialchars($company['name'] ?? 'Loja');

    $subtotal = 0;
    foreach ($items as $it) $subtotal += (float)$it['subtotal'];
    $freight = (float)($o['freight_amount'] ?? 0);
    $total = $subtotal + $freight;

    $rowsHtml = '';
    foreach ($items as $i => $it) {
        $n = $i + 1;
        $rowsHtml .= "<tr><td style='text-align:center'>{$n}</td><td>".htmlspecialchars($it['product_code'] ?? '')."</td>"
            ."<td>".htmlspecialchars($it['description'])."</td>"
            ."<td style='text-align:center'>".rtrim(rtrim(number_format((float)$it['quantity'],3,',','.'),'0'),',')."</td>"
            ."<td style='text-align:right'>R$ ".number_format((float)$it['unit_price'],2,',','.')."</td>"
            ."<td style='text-align:right'>R$ ".number_format((float)$it['subtotal'],2,',','.')."</td></tr>";
    }

    $orderDate = $o['order_date'] ? date('d/m/Y', strtotime($o['order_date'])) : date('d/m/Y', strtotime($o['created_at']));
    $estDel = $o['estimated_delivery'] ? date('d/m/Y', strtotime($o['estimated_delivery'])) : '–';
    $statusMap = ['pending'=>'Pendente','confirmed'=>'Confirmado','processing'=>'Processando','shipped'=>'Enviado','out_for_delivery'=>'Saiu p/ entrega','delivered'=>'Entregue','returned'=>'Devolvido','cancelled'=>'Cancelado'];
    $stLabel = $statusMap[$o['status']] ?? $o['status'];

    $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>'
        .'*{margin:0;padding:0;box-sizing:border-box}'
        .'body{font-family:Arial,Helvetica,sans-serif;font-size:12px;color:#333;padding:30px}'
        .'.header{display:flex;justify-content:space-between;align-items:flex-start;border-bottom:3px solid #1a6cf6;padding-bottom:15px;margin-bottom:20px}'
        .'.header h1{color:#1a6cf6;font-size:22px;margin-bottom:4px}'
        .'.header .num{font-size:16px;font-weight:700;color:#1a6cf6;text-align:right}'
        .'.header .dt{font-size:11px;color:#666;text-align:right}'
        .'.info{display:flex;gap:30px;margin-bottom:20px}'
        .'.info-box{flex:1;background:#f8f9fa;border:1px solid #e0e0e0;border-radius:6px;padding:12px}'
        .'.info-box h3{font-size:11px;color:#1a6cf6;text-transform:uppercase;margin-bottom:8px;letter-spacing:.5px}'
        .'.info-box p{margin-bottom:3px;font-size:12px}'
        .'table{width:100%;border-collapse:collapse;margin-bottom:16px}'
        .'thead th{background:#1a6cf6;color:#fff;padding:8px 10px;font-size:11px;text-align:left}'
        .'tbody td{padding:7px 10px;border-bottom:1px solid #eee;font-size:12px}'
        .'tbody tr:nth-child(even){background:#f8f9fc}'
        .'.totals{width:280px;margin-left:auto}'
        .'.totals tr td{padding:5px 10px;font-size:12px}'
        .'.totals .grand{font-size:14px;font-weight:700;color:#1a6cf6;border-top:2px solid #1a6cf6}'
        .'.footer{margin-top:30px;padding-top:12px;border-top:1px solid #ddd;text-align:center;font-size:10px;color:#999}'
        .'</style></head><body>'
        ."<div class='header'><div><h1>{$cname}</h1><p style='font-size:11px;color:#666'>".htmlspecialchars($company['address'] ?? '')."</p></div>"
        ."<div><div class='num'>".htmlspecialchars($o['order_number'])."</div><div class='dt'>Data: {$orderDate}</div><div class='dt'>Previsão: {$estDel}</div><div class='dt'>Status: {$stLabel}</div></div></div>"
        ."<div class='info'>"
        ."<div class='info-box'><h3>Cliente</h3><p><strong>".htmlspecialchars($o['customer_name'] ?? '–')."</strong></p><p>Tel: ".htmlspecialchars($o['customer_phone'] ?? '–')."</p>"
        .($o['customer_email'] ? "<p>Email: ".htmlspecialchars($o['customer_email'])."</p>" : "")
        .($o['customer_doc'] ? "<p>Doc: ".htmlspecialchars($o['customer_doc'])."</p>" : "")."</div>"
        ."<div class='info-box'><h3>Entrega</h3><p>".htmlspecialchars($o['shipping_address'] ?? '–')."</p>"
        .($o['tracking_code'] ? "<p>Rastreio: <strong>".htmlspecialchars($o['tracking_code'])."</strong></p>" : "")
        .($o['carrier'] ? "<p>Transportadora: ".htmlspecialchars($o['carrier'])."</p>" : "")."</div></div>"
        ."<table><thead><tr><th style='width:30px;text-align:center'>#</th><th style='width:80px'>Código</th><th>Descrição</th><th style='width:60px;text-align:center'>Qtd</th><th style='width:90px;text-align:right'>Unit.</th><th style='width:90px;text-align:right'>Total</th></tr></thead><tbody>{$rowsHtml}</tbody></table>"
        ."<table class='totals'><tr><td>Subtotal</td><td style='text-align:right'>R$ ".number_format($subtotal,2,',','.')."</td></tr>"
        ."<tr><td>Frete</td><td style='text-align:right'>R$ ".number_format($freight,2,',','.')."</td></tr>"
        ."<tr class='grand'><td>TOTAL</td><td style='text-align:right'>R$ ".number_format($total,2,',','.')."</td></tr></table>"
        .($o['notes'] ? "<p style='margin-top:10px;font-size:11px'><strong>Observações:</strong> ".htmlspecialchars($o['notes'])."</p>" : "")
        ."<div class='footer'>Documento gerado em ".date('d/m/Y H:i')." — {$cname}</div>"
        .'</body></html>';

    header('Content-Type: text/html; charset=utf-8');
    header('Content-Disposition: inline; filename="'.($o['order_number'] ?? 'pedido').'.html"');
    echo $html;
    exit;
},$A);

// Enviar pedido via WhatsApp (resumo em texto)
$router->post('/api/orders/{id}/send-whatsapp', function(Request $req){
    $id = (int)$_GET['id']; $cid = companyId();
    $o = DB::row("SELECT * FROM orders WHERE id=? AND company_id=?", [$id, $cid]);
    if (!$o) Response::notFound();
    $phone = preg_replace('/\D/', '', $o['customer_phone'] ?? '');
    if (strlen($phone) < 10) Response::error('Telefone do cliente inválido ou não informado.', 422);

    $items = DB::rows("SELECT * FROM order_items WHERE order_id=? ORDER BY id", [$id]);
    $company = DB::row("SELECT * FROM companies WHERE id=?", [$cid]);
    $cname = $company['name'] ?? 'Loja';

    // Montar resumo em texto
    $subtotal = 0;
    $linhas = '';
    foreach ($items as $i => $it) {
        $n = $i + 1;
        $qty = rtrim(rtrim(number_format((float)$it['quantity'], 3, ',', '.'), '0'), ',');
        $unit = number_format((float)$it['unit_price'], 2, ',', '.');
        $line = (float)$it['subtotal'];
        $subtotal += $line;
        $linhas .= "{$n}. {$it['description']} — {$qty} x R$ {$unit} = R$ " . number_format($line, 2, ',', '.') . "\n";
    }
    $freight = (float)($o['freight_amount'] ?? 0);
    $total = $subtotal + $freight;

    $orderDate = $o['order_date'] ? date('d/m/Y', strtotime($o['order_date'])) : date('d/m/Y', strtotime($o['created_at']));
    $estDel = $o['estimated_delivery'] ? date('d/m/Y', strtotime($o['estimated_delivery'])) : '–';

    $msg = "📦 *PEDIDO {$o['order_number']}*\n";
    $msg .= "🏪 {$cname}\n";
    $msg .= "📅 Data: {$orderDate}\n";
    $msg .= "🚚 Previsão entrega: {$estDel}\n\n";
    $msg .= "👤 *Cliente:* {$o['customer_name']}\n";
    if ($o['shipping_address']) $msg .= "📍 {$o['shipping_address']}\n";
    $msg .= "\n━━━━━━━━━━━━━━━━━━━━\n";
    $msg .= "📋 *ITENS:*\n{$linhas}";
    $msg .= "━━━━━━━━━━━━━━━━━━━━\n";
    $msg .= "Subtotal: R$ " . number_format($subtotal, 2, ',', '.') . "\n";
    $msg .= "Frete: R$ " . number_format($freight, 2, ',', '.') . "\n";
    $msg .= "💰 *TOTAL: R$ " . number_format($total, 2, ',', '.') . "*\n\n";
    $msg .= "Obrigado pela preferência! 😊";

    // Buscar terminal ativo para envio
    $terminal = DB::row("SELECT * FROM terminals WHERE company_id=? AND status='connected' ORDER BY id LIMIT 1", [$cid]);
    if (!$terminal) Response::error('Nenhum terminal WhatsApp conectado.', 422);

    require_once __DIR__ . '/ZapiService.php';
    $zapi = new ZapiService($terminal);
    $result = $zapi->sendText($phone, $msg);

    if (isset($result['error']) || ($result['_code'] ?? 0) >= 400) {
        Response::error('Falha ao enviar WhatsApp: ' . ($result['error'] ?? json_encode($result)), 500);
    }

    Response::ok($result, 'Pedido enviado via WhatsApp.');
},$A);

$router->get('/api/orders/{id}', function(Request $req){
    $o = DB::row("SELECT * FROM orders WHERE id=? AND company_id=?", [(int)$_GET['id'], companyId()]);
    if (!$o) Response::notFound();
    $o['items']   = DB::rows("SELECT * FROM order_items WHERE order_id=? ORDER BY id", [(int)$_GET['id']]);
    $o['history'] = DB::rows("SELECT * FROM order_history WHERE order_id=? ORDER BY created_at DESC", [(int)$_GET['id']]);
    Response::ok($o);
},$A);

$router->put('/api/orders/{id}', function(Request $req){
    $id=(int)$_GET['id']; $cid=companyId();
    $old = DB::row("SELECT status FROM orders WHERE id=? AND company_id=?", [$id, $cid]);
    if (!$old) Response::notFound();

    $data = $req->only(['status','tracking_code','carrier','estimated_delivery','delivered_at','notes','customer_name','customer_phone','total_amount','shipping_address','order_date','freight_amount']);

    $items = $req->get('items');
    if (is_array($items)) {
        $subtotal = syncOrderItems($id, $items);
        $freight = (float)($data['freight_amount'] ?? $req->get('freight_amount', 0));
        $data['total_amount'] = $subtotal + $freight;
        $data['items_json'] = json_encode($items, JSON_UNESCAPED_UNICODE);
    }

    DB::update('orders', $data, "id=? AND company_id=?", [$id, $cid]);
    if (isset($data['status']) && $data['status'] !== $old['status']) {
        DB::insert('order_history', ['order_id'=>$id, 'company_id'=>$cid, 'status'=>$data['status'], 'note'=>$req->get('status_note'), 'created_by'=>userId()]);
    }
    Response::ok(null, 'Atualizado.');
},$A);

$router->delete('/api/orders/{id}', function(Request $req){
    DB::softDelete('orders', "id=? AND company_id=?", [(int)$_GET['id'], companyId()]);
    Response::ok(null, 'Removido.');
},$SUP);

// ═══════════════════════════════════════════════════════════
// TRANSMISSÕES
// ═══════════════════════════════════════════════════════════
$router->get('/api/broadcasts', function(Request $req){
    $page=(int)$req->get('page',1);
    Response::paginated(DB::paginate("SELECT bl.*,t.name as terminal_name,u.name as created_by_name FROM broadcast_lists bl LEFT JOIN terminals t ON t.id=bl.terminal_id LEFT JOIN users u ON u.id=bl.created_by WHERE bl.company_id=? ORDER BY bl.created_at DESC",[companyId()],$page,20));
},$A);

$router->post('/api/broadcasts', function(Request $req){
    $channel=$req->get('channel','whatsapp');
    $needTerminal=in_array($channel,['whatsapp','both']);
    $rules=['name'=>'required'];
    if($needTerminal)$rules['terminal_id']='required';
    $v=new Validator(); if(!$v->check($req->body,$rules)) Response::error('Dados inválidos.',422,$v->errors());
    $data=$req->only(['name','description','terminal_id','message_type','message_content','media_url','media_caption','filename','scheduled_at','interval_sec','use_first_name','channel','email_subject','email_body']);
    if(!isset($data['channel'])||!$data['channel'])$data['channel']='whatsapp';
    $data['status']=$req->get('scheduled_at')?'scheduled':'draft';
    $data['created_by']=userId();
    $id=DB::insert('broadcast_lists',$data);
    Response::ok(['id'=>$id],'Lista criada.',201);
},$SUP);

$router->get('/api/broadcasts/template', function(Request $req){
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="modelo_contatos_transmissao.csv"');
    echo "\xEF\xBB\xBF";
    echo "telefone,nome,email\n5511999998888,João Silva,joao@email.com\n5511988887777,Maria Santos,\n";
    exit;
},$A);

$router->get('/api/broadcasts/{id}', function(Request $req){
    $bl=DB::row("SELECT * FROM broadcast_lists WHERE id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    if(!$bl) Response::notFound();
    $bl['summary']=DB::rows("SELECT status,COUNT(*) as total FROM broadcast_contacts WHERE broadcast_id=? GROUP BY status",[(int)$_GET['id']]);
    Response::ok($bl);
},$A);

$router->get('/api/broadcasts/{id}/contacts', function(Request $req){
    $page=(int)$req->get('page',1);
    Response::paginated(DB::paginate("SELECT * FROM broadcast_contacts WHERE broadcast_id=? ORDER BY id",[(int)$_GET['id']],$page,50));
},$A);

$router->post('/api/broadcasts/{id}/contacts', function(Request $req){
    $id=(int)$_GET['id']; $cid=companyId();
    $phone=preg_replace('/\D/','',$req->get('phone',''));
    if(strlen($phone)<10) Response::error('Telefone inválido.');
    $c=DB::row("SELECT id,name,email FROM contacts WHERE company_id=? AND phone=? LIMIT 1",[$cid,$phone]);
    $emailVal=$req->get('email')??($c['email']??null);
    DB::insert('broadcast_contacts',['broadcast_id'=>$id,'company_id'=>$cid,'contact_id'=>$c['id']??null,'phone'=>$phone,'name'=>$req->get('name')??($c['name']??null),'email'=>$emailVal?:null,'status'=>'pending']);
    DB::run("UPDATE broadcast_lists SET total_contacts=(SELECT COUNT(*) FROM broadcast_contacts WHERE broadcast_id=?) WHERE id=?",[$id,$id]);
    Response::ok(null,'Contato adicionado.');
},$A);

$router->post('/api/broadcasts/{id}/import-contacts', function(Request $req){
    $id=(int)$_GET['id']; $cid=companyId();
    if(!isset($_FILES['file'])) Response::error('Arquivo não enviado.',400);
    $f=$_FILES['file']; $dest=sys_get_temp_dir().'/'.uniqid('bc_').basename($f['name']);
    move_uploaded_file($f['tmp_name'],$dest);
    $r=ImportService::broadcastContacts($id,$cid,$dest); @unlink($dest);
    Response::ok($r);
},$SUP);

$router->post('/api/broadcasts/{id}/import-from-terminal', function(Request $req){
    $id=(int)$_GET['id']; $cid=companyId();
    $contacts=DB::rows("SELECT * FROM contacts WHERE company_id=? AND opt_out=0 AND blocked=0 AND deleted_at IS NULL ORDER BY name",[$cid]);
    $added=0;
    foreach($contacts as $c){
        $exists=DB::val("SELECT COUNT(*) FROM broadcast_contacts WHERE broadcast_id=? AND phone=?",[$id,$c['phone']]);
        if($exists) continue;
        DB::insert('broadcast_contacts',['broadcast_id'=>$id,'company_id'=>$cid,'contact_id'=>$c['id'],'phone'=>$c['phone'],'name'=>$c['name'],'status'=>'pending']);
        $added++;
    }
    DB::run("UPDATE broadcast_lists SET total_contacts=(SELECT COUNT(*) FROM broadcast_contacts WHERE broadcast_id=?) WHERE id=?",[$id,$id]);
    Response::ok(['added'=>$added]);
},$SUP);

$router->post('/api/broadcasts/{id}/send', function(Request $req){
    $id=(int)$_GET['id']; $cid=companyId();
    $bl=DB::row("SELECT * FROM broadcast_lists WHERE id=? AND company_id=?",[$id,$cid]);
    if(!$bl) Response::notFound();
    if(!$bl['terminal_id']) Response::error('Configure um terminal antes de enviar.',400);
    $total=DB::val("SELECT COUNT(*) FROM broadcast_contacts WHERE broadcast_id=? AND status='pending'",[$id]);
    if(!$total) Response::error('Nenhum contato pendente.',400);
    DB::run("UPDATE broadcast_lists SET status='sending',scheduled_at=NULL WHERE id=?",[$id]);
    Response::ok(null,"Transmissão iniciada para $total contatos.");
},$SUP);

$router->post('/api/broadcasts/{id}/schedule', function(Request $req){
    $at=$req->get('scheduled_at'); if(!$at) Response::error('Data/hora obrigatória.');
    DB::run("UPDATE broadcast_lists SET status='scheduled',scheduled_at=? WHERE id=? AND company_id=?",[$at,(int)$_GET['id'],companyId()]);
    Response::ok(null,'Agendado.');
},$SUP);

$router->post('/api/broadcasts/{id}/pause', function(Request $req){
    DB::run("UPDATE broadcast_lists SET status='paused' WHERE id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Pausado.');
},$SUP);

$router->put('/api/broadcasts/{id}', function(Request $req){
    $id=(int)$_GET['id'];
    $bl=DB::row("SELECT id,status FROM broadcast_lists WHERE id=? AND company_id=?",[$id,companyId()]);
    if(!$bl) Response::notFound();
    if(!in_array($bl['status'],['draft','paused','scheduled'])) Response::error('Apenas rascunhos, pausados ou agendados podem ser editados.',422);
    $allowed=['name','description','terminal_id','message_type','message_content','media_url','media_caption','filename','scheduled_at','interval_sec','use_first_name','channel','email_subject','email_body'];
    $body=$req->only($allowed);
    $data=array_filter($body,fn($v)=>$v!==null&&$v!=='');
    foreach(['media_url','message_content','media_caption','filename'] as $f){
        if(array_key_exists($f,$body)) $data[$f]=$body[$f];
    }
    if(empty($data)) Response::error('Nenhum dado para atualizar.',422);
    $schedAt=$req->get('scheduled_at');
    if($schedAt!==null){
        $data['scheduled_at']=$schedAt?:null;
        $data['status']=$schedAt?'scheduled':'draft';
    }
    $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($data)));
    $vals=array_values($data);
    $vals[]=$id;$vals[]=companyId();
    DB::run("UPDATE broadcast_lists SET {$sets} WHERE id=? AND company_id=?",$vals);
    Response::ok(['id'=>$id],'Campanha atualizada.');
},$A);

$router->delete('/api/broadcasts/{id}', function(Request $req){
    $id=(int)$_GET['id'];
    $bl=DB::row("SELECT id FROM broadcast_lists WHERE id=? AND company_id=?",[$id,companyId()]);
    if(!$bl) Response::notFound();
    DB::run("DELETE FROM broadcast_contacts WHERE broadcast_id=?",[$id]);
    DB::run("DELETE FROM broadcast_lists WHERE id=? AND company_id=?",[$id,companyId()]);
    Response::ok([],'Campanha excluída.');
},$A);

$router->post('/api/broadcasts/{id}/cancel', function(Request $req){
    $id=(int)$_GET['id'];
    DB::run("UPDATE broadcast_lists SET status='cancelled' WHERE id=? AND company_id=?",[$id,companyId()]);
    Response::ok([],'Cancelado.');
},$A);

// ═══════════════════════════════════════════════════════════
// SMTP SETTINGS
// ═══════════════════════════════════════════════════════════
$router->get('/api/settings/smtp', function(Request $req){
    $row=DB::row("SELECT value FROM settings WHERE company_id=? AND `key`='smtp_config'",[companyId()]);
    $cfg=$row?json_decode($row['value'],true):[];
    if(isset($cfg['pass']))$cfg['pass']=''; // nunca expõe senha
    Response::ok($cfg??[]);
},$A);

$router->post('/api/settings/smtp', function(Request $req){
    $cfg=$req->only(['host','port','enc','user','from_email','from_name']);
    // Senha: só atualiza se foi enviada
    $pass=$req->get('pass','');
    if($pass){
        $existing=DB::row("SELECT value FROM settings WHERE company_id=? AND `key`='smtp_config'",[companyId()]);
        $prev=$existing?json_decode($existing['value'],true):[];
        $cfg['pass']=$pass;
    } else {
        $existing=DB::row("SELECT value FROM settings WHERE company_id=? AND `key`='smtp_config'",[companyId()]);
        $prev=$existing?json_decode($existing['value'],true):[];
        $cfg['pass']=$prev['pass']??'';
    }
    $cfg['port']=(int)($cfg['port']??587);
    DB::upsert('settings',['company_id'=>companyId(),'key'=>'smtp_config','value'=>json_encode($cfg)],['value','updated_at']);
    Response::ok(null,'SMTP salvo.');
},$A);

$router->post('/api/settings/smtp/test', function(Request $req){
    $to=trim($req->get('to',''));
    if(!$to||!filter_var($to,FILTER_VALIDATE_EMAIL)) Response::error('E-mail de destino inválido.',422);
    $row=DB::row("SELECT value FROM settings WHERE company_id=? AND `key`='smtp_config'",[companyId()]);
    if(!$row) Response::error('Configure o SMTP primeiro.',400);
    $cfg=json_decode($row['value'],true);
    if(empty($cfg['host'])||empty($cfg['from_email'])) Response::error('Config SMTP incompleta.',400);

    // Classe SMTP inline para teste
    $host=$cfg['host']; $port=(int)($cfg['port']??587);
    $enc=strtolower($cfg['enc']??'tls');
    $ctx=stream_context_create(['ssl'=>['verify_peer'=>false,'verify_peer_name'=>false]]);
    $timeout=10;
    if($enc==='ssl') $conn=@stream_socket_client("ssl://{$host}:{$port}",$errno,$errstr,$timeout,STREAM_CLIENT_CONNECT,$ctx);
    else             $conn=@stream_socket_client("tcp://{$host}:{$port}",$errno,$errstr,$timeout);
    if(!$conn) Response::error("Falha ao conectar em {$host}:{$port} — {$errstr}",500);
    stream_set_timeout($conn,10);
    $rd=function()use(&$conn){$r='';while($l=fgets($conn,512)){$r.=$l;if(strlen($l)>3&&$l[3]===' ')break;}return $r;};
    $cm=function($c)use(&$conn,&$rd){fwrite($conn,$c."\r\n");return $rd();};
    $rd(); // 220
    $cm('EHLO localhost');
    if($enc==='tls'){$cm('STARTTLS');stream_socket_enable_crypto($conn,true,STREAM_CRYPTO_METHOD_TLS_CLIENT);$cm('EHLO localhost');}
    if(!empty($cfg['user'])&&!empty($cfg['pass'])){$cm('AUTH LOGIN');$cm(base64_encode($cfg['user']));$cm(base64_encode($cfg['pass']));}
    $frm=$cfg['from_email'];
    $cm("MAIL FROM:<{$frm}>");
    $cm("RCPT TO:<{$to}>");
    $cm('DATA');
    $subj='=?UTF-8?B?'.base64_encode('ZapCRM — Teste de SMTP').'?=';
    $body="From: ".($cfg['from_name']?'"'.$cfg['from_name'].'" <'.$frm.'>'  :$frm)."\r\nTo: {$to}\r\nSubject: {$subj}\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nE-mail de teste do ZapCRM. SMTP configurado com sucesso!\r\n\r\n.\r\n";
    fwrite($conn,$body);
    $resp=$rd();
    $cm('QUIT');
    fclose($conn);
    if(str_starts_with(trim($resp),'250')) Response::ok(null,'E-mail de teste enviado com sucesso!');
    else Response::error('Servidor SMTP rejeitou o envio: '.trim($resp),500);
},$A);

// ═══════════════════════════════════════════════════════════
// AGENDA
// ═══════════════════════════════════════════════════════════
$router->get('/api/schedules', function(Request $req){
    $from=$req->get('from',date('Y-m-d')); $to=$req->get('to',date('Y-m-d',strtotime('+30 days')));
    $rows=DB::rows("SELECT s.*,ct.name as contact_name,ct.phone,u.name as agent_name,t.name as terminal_name FROM schedules s LEFT JOIN contacts ct ON ct.id=s.contact_id LEFT JOIN users u ON u.id=s.assigned_to LEFT JOIN terminals t ON t.id=s.terminal_id WHERE s.company_id=? AND DATE(s.scheduled_at) BETWEEN ? AND ? ORDER BY s.scheduled_at",[companyId(),$from,$to]);
    Response::ok($rows);
},$A);

$router->post('/api/schedules', function(Request $req){
    $v=new Validator(); if(!$v->check($req->body,['title'=>'required','scheduled_at'=>'required'])) Response::error('Título e data obrigatórios.',422,$v->errors());
    $data=$req->only(['contact_id','terminal_id','assigned_to','title','description','type','scheduled_at','recurrence','message_content','message_type','media_url']);
    $data['created_by']=userId(); $data['status']='pending';
    Response::ok(['id'=>DB::insert('schedules',$data)],'Agendado.',201);
},$A);

$router->put('/api/schedules/{id}', function(Request $req){
    DB::update('schedules',$req->only(['title','description','scheduled_at','status','message_content']),"id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Atualizado.');
},$A);

$router->delete('/api/schedules/{id}', function(Request $req){
    DB::run("UPDATE schedules SET status='cancelled' WHERE id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Cancelado.');
},$A);

// ═══════════════════════════════════════════════════════════
// DIRETRIZES IA
// ═══════════════════════════════════════════════════════════
$router->get('/api/ai-guidelines', function(Request $req){
    $g=DB::row("SELECT * FROM ai_guidelines WHERE company_id=?",[companyId()]);
    if($g&&$g['office_hours']) $g['office_hours']=json_decode($g['office_hours'],true);
    Response::ok($g);
},$A);

$router->post('/api/ai/generate-text', function(Request $req){
    $claudeKey = env('CLAUDE_API_KEY','');
    if(!$claudeKey) Response::error('CLAUDE_API_KEY não configurada.',500);

    $prompt   = trim($req->get('prompt',''));
    $imageUrl = trim($req->get('image_url',''));
    if(!$prompt) Response::error('Prompt obrigatório.',422);

    // Monta mensagem para a API do Claude
    $userContent = [];

    // Se veio URL de imagem, inclui como bloco de imagem
    if($imageUrl && str_starts_with($imageUrl,'http')){
        // Baixa a imagem e converte para base64 inline
        $imgCh = curl_init($imageUrl);
        curl_setopt_array($imgCh,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_SSL_VERIFYPEER=>false,CURLOPT_FOLLOWLOCATION=>true]);
        $imgData = curl_exec($imgCh);
        $imgMime = curl_getinfo($imgCh,CURLINFO_CONTENT_TYPE);
        curl_close($imgCh);
        if($imgData && str_starts_with($imgMime,'image/')){
            $userContent[] = [
                'type'   => 'image',
                'source' => ['type'=>'base64','media_type'=>$imgMime,'data'=>base64_encode($imgData)]
            ];
        }
    }
    $userContent[] = ['type'=>'text','text'=>$prompt];

    $payload = [
        'model'      => 'claude-haiku-4-5-20251001',
        'max_tokens' => 300,
        'messages'   => [['role'=>'user','content'=>$userContent]],
        'system'     => 'Você é um especialista em marketing para loja de pisos e revestimentos. Responda APENAS com o texto solicitado, sem introduções, explicações ou aspas.',
    ];

    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true, CURLOPT_POST=>true,
        CURLOPT_POSTFIELDS=>json_encode($payload),
        CURLOPT_HTTPHEADER=>['Content-Type: application/json','x-api-key: '.$claudeKey,'anthropic-version: 2023-06-01'],
        CURLOPT_TIMEOUT=>30, CURLOPT_SSL_VERIFYPEER=>false,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);

    $r = json_decode($resp,true);
    if($code===200 && isset($r['content'][0]['text'])){
        $text = trim($r['content'][0]['text']);
        Response::ok(['text'=>$text],'OK');
    }else{
        $err = $r['error']['message'] ?? ('HTTP '.$code);
        Response::error('Erro na API Claude: '.$err, 500);
    }
},$A);

$router->post('/api/ai-guidelines', function(Request $req){
    $v=new Validator(); if(!$v->check($req->body,['system_prompt'=>'required'])) Response::error('System prompt obrigatório.',422,$v->errors());
    $fields=['claude_model','assistant_name','system_prompt','voice_tone','max_tokens','temperature','detect_intent','auto_transfer','transfer_keywords','greeting_message','farewell_message','out_of_hours_message','check_orders','check_stock','ia_assume_automatico','ia_retoma_inatividade','ia_minutos_retomar','ia_fora_horario','msg_fora_horario','ia_max_mensagens','transferir_intencoes'];
    $validModels=['claude-haiku-4-5-20251001','claude-sonnet-4-20250514','claude-sonnet-4-5-20250514','claude-opus-4-20250514'];
    if(isset($req->body['claude_model']) && !in_array($req->body['claude_model'],$validModels)) unset($req->body['claude_model']);
    $data=array_intersect_key($req->body,array_flip($fields));
    if(isset($req->body['office_hours'])) $data['office_hours']=json_encode($req->body['office_hours']);
    $exists=DB::val("SELECT COUNT(*) FROM ai_guidelines WHERE company_id=?",[companyId()]);
    $exists ? DB::update('ai_guidelines',$data,"company_id=?",[companyId()]) : DB::insert('ai_guidelines',array_merge($data,['company_id'=>companyId()]));
    Response::ok(null,'Diretrizes salvas.');
},$ADM);

// ═══════════════════════════════════════════════════════════
// USUÁRIOS
// ═══════════════════════════════════════════════════════════
$router->get('/api/users', function(Request $req){
    Response::ok(DB::rows("SELECT id,name,email,role,active,avatar_url,last_login_at,endereco,numero,bairro,cidade,estado,cep FROM users WHERE company_id=? AND deleted_at IS NULL ORDER BY name",[companyId()]));
},$ADM);

$router->post('/api/users', function(Request $req){
    $v=new Validator(); if(!$v->check($req->body,['name'=>'required','email'=>'required|email','password'=>'required|min:6','role'=>'required'])) Response::error('Dados inválidos.',422,$v->errors());
    $exists=DB::val("SELECT COUNT(*) FROM users WHERE email=? AND company_id=? AND deleted_at IS NULL",[$req->get('email'),companyId()]);
    if($exists) Response::error('E-mail já cadastrado.',409);
    $id=DB::insert('users',['name'=>$req->get('name'),'email'=>$req->get('email'),'password_hash'=>password_hash($req->get('password'),PASSWORD_BCRYPT,['cost'=>12]),'role'=>$req->get('role'),'endereco'=>$req->get('endereco')?:null,'numero'=>$req->get('numero')?:null,'bairro'=>$req->get('bairro')?:null,'cidade'=>$req->get('cidade')?:null,'estado'=>$req->get('estado')?:null,'cep'=>$req->get('cep')?:null]);
    Response::ok(['id'=>$id],'Usuário criado.',201);
},$ADM);

$router->put('/api/users/{id}', function(Request $req){
    $data=array_intersect_key($req->body,array_flip(['name','role','active','endereco','numero','bairro','cidade','estado','cep']));
    if(!empty($req->body['password'])) $data['password_hash']=password_hash($req->body['password'],PASSWORD_BCRYPT,['cost'=>12]);
    DB::update('users',$data,"id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Atualizado.');
},$ADM);

$router->delete('/api/users/{id}', function(Request $req){
    if((int)$_GET['id']===userId()) Response::error('Não pode remover a si mesmo.');
    DB::softDelete('users',"id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Removido.');
},$ADM);

// ═══════════════════════════════════════════════════════════
// TERMINAIS
// ═══════════════════════════════════════════════════════════
$router->get('/api/terminals', function(Request $req){
    Response::ok(DB::rows("SELECT id,name,phone_number,zapi_instance,status,daily_msg_count,daily_msg_date,last_status_at,active,limite_massa_por_envio,limite_massa_por_dia,intervalo_segundos FROM terminals WHERE company_id=? AND active=1 ORDER BY name",[companyId()]));
},$ADM);

$router->post('/api/terminals', function(Request $req){
    $v=new Validator(); if(!$v->check($req->body,['name'=>'required','zapi_instance'=>'required','zapi_token'=>'required'])) Response::error('Dados inválidos.',422,$v->errors());
    $inst=trim($req->get('zapi_instance'));
    $exists=DB::val("SELECT COUNT(*) FROM terminals WHERE company_id=? AND zapi_instance=? AND active=1",[companyId(),$inst]);
    if($exists) Response::error('Instance ID já cadastrado.',409);
    $id=DB::insert('terminals',['name'=>trim($req->get('name')),'zapi_instance'=>$inst,'zapi_token'=>trim($req->get('zapi_token')),'zapi_client_token'=>trim($req->get('zapi_client_token',''))?:null,'phone_number'=>preg_replace('/\D/','',$req->get('phone_number',''))?:null,'status'=>'waiting']);
    // Configura webhook automaticamente
    $t=DB::row("SELECT * FROM terminals WHERE id=?",[$id]);
    $wh=(env('APP_URL','https://'.$_SERVER['HTTP_HOST'])).'/webhook?i='.$inst;
    try{ (new ZapiService($t))->setWebhook($wh); }catch(Throwable){}
    // Verifica status inicial
    try{ $st=(new ZapiService($t))->status(); $connected=($st['connected']??false)||($st['status']??'')==='CONNECTED'; if($connected) DB::run("UPDATE terminals SET status='connected' WHERE id=?",[$id]); }catch(Throwable){}
    Response::ok(['id'=>$id,'webhook_url'=>$wh],'Terminal criado.',201);
},$ADM);

$router->put('/api/terminals/{id}', function(Request $req){
    $id=(int)$_GET['id'];
    $data=[];
    if($req->get('name'))              $data['name']=trim($req->get('name'));
    if($req->get('phone_number')!==null) $data['phone_number']=preg_replace('/\D/','',$req->get('phone_number'))?:null;
    if($req->get('zapi_token'))        $data['zapi_token']=trim($req->get('zapi_token'));
    if($req->get('zapi_client_token')) $data['zapi_client_token']=trim($req->get('zapi_client_token'));
    if($req->get('limite_massa_por_envio')!==null) $data['limite_massa_por_envio']=(int)$req->get('limite_massa_por_envio');
    if($req->get('limite_massa_por_dia')!==null)   $data['limite_massa_por_dia']=(int)$req->get('limite_massa_por_dia');
    if($req->get('intervalo_segundos')!==null)     $data['intervalo_segundos']=(int)$req->get('intervalo_segundos');
    if(!$data) Response::error('Nada para atualizar.');
    DB::update('terminals',$data,"id=? AND company_id=?",[$id,companyId()]);
    Response::ok(null,'Atualizado.');
},$ADM);

$router->delete('/api/terminals/{id}', function(Request $req){
    $id=(int)$_GET['id']; $cid=companyId();
    $open=DB::val("SELECT COUNT(*) FROM conversations WHERE terminal_id=? AND status!='closed'",[$id]);
    if($open) Response::error("Terminal tem $open conversa(s) aberta(s). Encerre antes de excluir.",409);
    $t=DB::row("SELECT * FROM terminals WHERE id=? AND company_id=?",[$id,$cid]);
    if($t) try{ (new ZapiService($t))->disconnect(); }catch(Throwable){}
    DB::run("UPDATE terminals SET active=0 WHERE id=? AND company_id=?",[$id,$cid]);
    Response::ok(null,'Terminal removido.');
},$ADM);

$router->get('/api/terminals/{id}/status', function(Request $req){
    $id=(int)$_GET['id'];
    $t=DB::row("SELECT * FROM terminals WHERE id=? AND company_id=? AND active=1",[$id,companyId()]);
    if(!$t) Response::notFound();
    $r=(new ZapiService($t))->status();
    $connected=($r['connected']??false)===true||($r['status']??'')==='CONNECTED'||($r['status']??'')==='connected';
    $status=$connected?'connected':'disconnected';
    $phone=$r['phone']??$r['number']??$r['me']['phone']??$t['phone_number']??null;
    DB::run("UPDATE terminals SET status=?,phone_number=COALESCE(?,phone_number),last_status_at=NOW() WHERE id=?",[$status,$phone??null,$id]);
    Response::ok(['status'=>$status,'phone'=>$phone,'raw'=>$r]);
},$ADM);

$router->get('/api/terminals/{id}/qrcode', function(Request $req){
    $t=DB::row("SELECT * FROM terminals WHERE id=? AND company_id=? AND active=1",[(int)$_GET['id'],companyId()]);
    if(!$t) Response::notFound();
    DB::run("UPDATE terminals SET status='waiting' WHERE id=?",[$t['id']]);
    Response::ok((new ZapiService($t))->qrcode());
},$ADM);

$router->post('/api/terminals/{id}/setup-webhook', function(Request $req){
    $t=DB::row("SELECT * FROM terminals WHERE id=? AND company_id=? AND active=1",[(int)$_GET['id'],companyId()]);
    if(!$t) Response::notFound();
    $url=(env('APP_URL','https://'.$_SERVER['HTTP_HOST'])).'/webhook?i='.$t['zapi_instance'];
    $r=(new ZapiService($t))->setWebhook($url);
    Response::ok(['webhook_url'=>$url,'result'=>$r],'Webhook configurado.');
},$ADM);

$router->post('/api/terminals/{id}/disconnect', function(Request $req){
    $t=DB::row("SELECT * FROM terminals WHERE id=? AND company_id=? AND active=1",[(int)$_GET['id'],companyId()]);
    if(!$t) Response::notFound();
    try { (new ZapiService($t))->disconnect(); } catch(\Throwable $e) {}
    DB::run("UPDATE terminals SET status='disconnected',last_status_at=NOW() WHERE id=?",[$t['id']]);
    Response::ok(null,'Terminal desconectado.');
},$ADM);

// ═══════════════════════════════════════════════════════════
// NOTIFICAÇÕES
// ═══════════════════════════════════════════════════════════
$router->get('/api/notifications', function(Request $req){
    $rows=DB::rows("SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 50",[userId()]);
    Response::ok($rows);
},$A);

$router->post('/api/notifications/read-all', function(Request $req){
    DB::run("UPDATE notifications SET read_at=NOW() WHERE user_id=? AND read_at IS NULL",[userId()]);
    Response::ok(null,'Marcadas como lidas.');
},$A);

$router->post('/api/notifications/{id}/read', function(Request $req){
    DB::run("UPDATE notifications SET read_at=NOW() WHERE id=? AND user_id=?",[(int)$_GET['id'],userId()]);
    Response::ok(null,'Lida.');
},$A);

// ═══════════════════════════════════════════════════════════
// RESPOSTAS RÁPIDAS
// ═══════════════════════════════════════════════════════════
$router->get('/api/quick-replies', function(Request $req){
    Response::ok(DB::rows("SELECT * FROM quick_replies WHERE company_id=? AND active=1 ORDER BY shortcut",[companyId()]));
},$A);

$router->post('/api/quick-replies', function(Request $req){
    $v=new Validator(); if(!$v->check($req->body,['shortcut'=>'required','title'=>'required','content'=>'required'])) Response::error('Dados inválidos.',422,$v->errors());
    $id=DB::insert('quick_replies',$req->only(['shortcut','title','content','type','media_url']));
    Response::ok(['id'=>$id],'Criada.',201);
},$A);

$router->delete('/api/quick-replies/{id}', function(Request $req){
    DB::run("UPDATE quick_replies SET active=0 WHERE id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Removida.');
},$A);

// ═══════════════════════════════════════════════════════════
// UPLOAD DE MÍDIA (para transmissões)
// ═══════════════════════════════════════════════════════════
$router->post('/api/media/upload', function(Request $req) {
    if (empty($_FILES['file'])) Response::error('Nenhum arquivo enviado.', 400);
    $file = $_FILES['file'];
    if ($file['error'] !== UPLOAD_ERR_OK) Response::error('Erro no upload: código '.$file['error'], 400);
    $maxSize = 16 * 1024 * 1024; // 16MB
    if ($file['size'] > $maxSize) Response::error('Arquivo muito grande (máx 16MB).', 400);

    $mime = $file['type'] ?: (function_exists('mime_content_type') ? mime_content_type($file['tmp_name']) : 'application/octet-stream');
    $ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!$mime || $mime === 'application/octet-stream') {
        $mimeMap = ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png',
                    'gif'=>'image/gif','webp'=>'image/webp','mp4'=>'video/mp4',
                    'mp3'=>'audio/mpeg','ogg'=>'audio/ogg','m4a'=>'audio/mp4',
                    'wav'=>'audio/wav','pdf'=>'application/pdf','webm'=>'video/webm'];
        $mime = $mimeMap[$ext] ?? 'application/octet-stream';
    }
    if (!$ext) {
        $extMap = ['image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif',
                   'image/webp'=>'webp','video/mp4'=>'mp4','video/webm'=>'webm',
                   'audio/mpeg'=>'mp3','audio/ogg'=>'ogg','audio/mp4'=>'m4a',
                   'application/pdf'=>'pdf'];
        $ext = $extMap[$mime] ?? 'bin';
    }

    $type = 'document';
    if (str_starts_with($mime, 'image/'))  $type = 'image';
    elseif (str_starts_with($mime, 'video/')) $type = 'video';
    elseif (str_starts_with($mime, 'audio/')) $type = 'audio';

    // ── Salva arquivo físico permanente em bc_media/ ───────────────────────────
    // Estratégia: guardar URL no banco em vez de base64, evitando truncamento e
    // eliminando a necessidade de converter na hora do envio
    $appUrl    = env('APP_URL', 'https://dimgrey-whale-142075.hostingersite.com');
    $mediaDir  = __DIR__ . '/bc_media';
    $slug      = 'bc_' . uniqid() . '_' . time() . '.' . $ext;
    $savedPath = null;
    $savedUrl  = null;

    if (!is_dir($mediaDir)) @mkdir($mediaDir, 0755, true);

    // Garante que existe .htaccess para servir os arquivos publicamente
    $htFile = $mediaDir . '/.htaccess';
    if (!file_exists($htFile)) {
        @file_put_contents($htFile,
            "Options -Indexes
<IfModule mod_rewrite.c>
  RewriteEngine Off
</IfModule>
"
        );
    }

    if (move_uploaded_file($file['tmp_name'], $mediaDir . '/' . $slug)) {
        $savedPath = $mediaDir . '/' . $slug;
        $savedUrl  = rtrim($appUrl, '/') . '/bc_media/' . $slug;
    }
    // ──────────────────────────────────────────────────────────────────────────

    // Retorna URL permanente (preferencial) OU base64 como fallback
    if ($savedUrl) {
        Response::ok([
            'type'    => $type,
            'mime'    => $mime,
            'name'    => $file['name'],
            'size'    => $file['size'],
            'url'     => $savedUrl,           // URL permanente — usar como media_url
            'base64'  => $savedUrl,           // compatibilidade: frontend usa MEDIA_B64 para preview
            'b64_raw' => $savedUrl,           // compatibilidade: frontend usa MEDIA_B64_RAW como media_url
        ], 'Upload OK');
    } else {
        // Fallback: base64 (compatibilidade com servidores sem permissão de escrita)
        $data = file_get_contents($file['tmp_name'] ?? $savedPath ?? '');
        $b64  = $data ? base64_encode($data) : '';
        Response::ok([
            'type'    => $type,
            'mime'    => $mime,
            'name'    => $file['name'],
            'size'    => $file['size'],
            'url'     => null,
            'base64'  => "data:{$mime};base64,{$b64}",
            'b64_raw' => $b64,
        ], 'Upload OK (base64 fallback)');
    }
}, $A);

// ═══════════════════════════════════════════════════════════
// DISPATCH
// ═══════════════════════════════════════════════════════════
// ── IMPORTAÇÃO DIRETA DE ARQUIVO (para arquivos grandes) ─────
$router->post('/api/products/import-file', function(Request $req){
    set_time_limit(300); // 5 minutos
    ini_set('memory_limit','256M');
    
    if(!isset($_FILES['file'])) Response::error('Arquivo não enviado.',400);
    $f=$_FILES['file'];
    if($f['error']!==UPLOAD_ERR_OK) Response::error('Erro no upload: '.$f['error'],400);
    
    $cid=companyId();
    $updateExisting=($_POST['update_existing']??'true')==='true';
    
    $content=file_get_contents($f['tmp_name']);
    $content=preg_replace('/^\xEF\xBB\xBF/','',$content);
    $content=str_replace("\r\n","\n",str_replace("\r","\n",$content));
    
    $firstLine=strtok($content,"\n");
    $sep=substr_count($firstLine,';')>=substr_count($firstLine,',')?';':',';
    
    $lines=array_values(array_filter(explode("\n",$content),fn($l)=>trim($l)!==''));
    if(!$lines) Response::error('Arquivo vazio.',400);
    
    $rawHeaders=str_getcsv(array_shift($lines),$sep);
    $headers=array_map(fn($h)=>trim(preg_replace('/^\xEF\xBB\xBF/','',$h)),$rawHeaders);
    
    $norm=fn($s)=>mb_strtolower(preg_replace('/[^a-z0-9]/i','',
        transliterator_transliterate('Any-Latin; Latin-ASCII',$s)??$s));
    
    $fieldSyns=[
        'name'       =>['nome','name','produto','item','titulo','material','descricao'],
        'sku'        =>['sku','codigo','cod','code','ref','referencia','codigoproduto','numero','id'],
        'category'   =>['categoria','category','grupo','tipo','departamento'],
        'brand'      =>['marca','brand','fabricante','fornecedor'],
        'price'      =>['precovenda','precodevenda','price','preco','pvenda','valorvenda','venda','pv'],
        'cost_price' =>['precocusto','precodecusto','custo','cost','pcusto'],
        'stock'      =>['estoquetotal','estoque','stock','quantidade','qtd','saldo','qt'],
        'min_stock'  =>['estoqueminimo','estoquemin','minstock','minimo'],
        'unit'       =>['unidade','unit','un'],
        'description'=>['descricao','description','obs','observacao','complemento'],
    ];
    
    $mapping=[];
    foreach($headers as $i=>$h){
        $hn=$norm($h);
        foreach($fieldSyns as $field=>$syns){
            if(isset($mapping[$field]))continue;
            foreach($syns as $s){
                if($hn===$s||str_contains($hn,$s)){$mapping[$field]=$i;break;}
            }
        }
    }
    
    if(!isset($mapping['name'])){
        Response::error('Coluna "Nome" não detectada. Colunas encontradas: '.implode(', ',$headers),400);
    }
    
    $cleanPrice=function($v){
        $v=preg_replace('/[R\$\s]/u','',trim((string)$v));
        // Remove separador de milhar (ponto) e converte vírgula decimal
        if(substr_count($v,'.')>1 || (str_contains($v,'.') && str_contains($v,','))){
            $v=str_replace('.','',str_replace(',','.',$v));
        } elseif(str_contains($v,',')){
            $v=str_replace(',','.',$v);
        }
        return is_numeric($v)&&(float)$v>0?(float)$v:null;
    };
    
    $imported=0;$updated=0;$errors=[];$total=count($lines);
    
    DB::begin();
    try{
        foreach($lines as $i=>$line){
            $line=trim($line);if(!$line)continue;
            try{
                $row=str_getcsv($line,$sep);
                $get=fn($field)=>isset($mapping[$field])?trim($row[$mapping[$field]]??''):'';
                $nm=$get('name');
                if(!$nm)continue;
                $sku=$get('sku');
                $existing=null;
                if($sku&&$updateExisting)
                    $existing=DB::row("SELECT id FROM products WHERE company_id=? AND sku=? AND deleted_at IS NULL",[$cid,$sku]);
                if(!$existing&&$updateExisting)
                    $existing=DB::row("SELECT id FROM products WHERE company_id=? AND name=? AND deleted_at IS NULL",[$cid,$nm]);
                
                $cat=$get('category');
                // Remove prefixo numérico de categoria: "226 - BLUKIT" -> "BLUKIT"
                $cat=preg_replace('/^\d+\s*-\s*/','',trim($cat));
                
                $data=[
                    'name'=>mb_substr($nm,0,300),
                    'sku'=>$sku?:null,
                    'category'=>mb_substr($cat,0,100)?:null,
                    'brand'=>mb_substr($get('brand'),0,100)?:null,
                    'price'=>$cleanPrice($get('price')),
                    'cost_price'=>$cleanPrice($get('cost_price')),
                    'stock'=>max(0,(int)($get('stock')?:0)),
                    'min_stock'=>max(0,(int)($get('min_stock')?:0)),
                    'unit'=>$get('unit')?:'un',
                    'description'=>mb_substr($get('description'),0,500)?:null,
                    'images'=>'[]',
                    'source'=>'import',
                ];
                if($existing){
                    unset($data['source']);
                    DB::update('products',$data,"id=? AND company_id=?",[$existing['id'],$cid]);
                    $updated++;
                }else{
                    DB::insert('products',$data);
                    $imported++;
                }
            }catch(Throwable $ex){
                if(count($errors)<20)$errors[]="L".($i+2).": ".$ex->getMessage();
            }
        }
        DB::commit();
    }catch(Throwable $ex){
        DB::rollback();
        Response::error('Erro fatal: '.$ex->getMessage(),500);
    }
    
    Response::ok(['imported'=>$imported,'updated'=>$updated,'errors'=>$errors,'total'=>$total,
        'mapping_used'=>array_map(fn($i)=>$headers[$i]??'?',$mapping)]);
});


// ── CRIAR ÍNDICES NO BANCO ────────────────────────────────────
$router->post('/api/admin/create-indexes', function(Request $req){
    $idxs=[
        "CREATE INDEX IF NOT EXISTS idx_products_company_name ON products(company_id, name(100))",
        "CREATE INDEX IF NOT EXISTS idx_products_company_cat  ON products(company_id, category(50))",
        "CREATE INDEX IF NOT EXISTS idx_products_company_sku  ON products(company_id, sku(50))",
        "CREATE INDEX IF NOT EXISTS idx_products_stock        ON products(company_id, stock)",
        "CREATE INDEX IF NOT EXISTS idx_messages_conv         ON messages(conversation_id, created_at)",
        "CREATE INDEX IF NOT EXISTS idx_convs_company         ON conversations(company_id, status, updated_at)",
        "CREATE INDEX IF NOT EXISTS idx_contacts_phone        ON contacts(company_id, phone(20))",
    ];
    $done=[];
    foreach($idxs as $sql){
        try{DB::run($sql);$done[]=$sql;}
        catch(Throwable $ex){$done[]='SKIP: '.$ex->getMessage();}
    }
    Response::ok(['indexes'=>$done]);
});


// ── EXPORTAÇÃO DE PRODUTOS ────────────────────────────────────
$router->get('/api/products/export', function(Request $req){
    $cid=companyId();
    $fmt=$req->get('format','excel');
    $where="company_id=? AND deleted_at IS NULL"; $p=[$cid];
    $s=$req->get('search'); $cat=$req->get('category');
    if($s){$where.=" AND (name LIKE ? OR sku LIKE ?)";$p[]="$s%";$p[]="$s%";}
    if($cat){$where.=" AND category=?";$p[]=$cat;}
    if($req->get('with_stock')){$where.=" AND stock>0";}
    if($req->get('no_stock')){$where.=" AND stock<=0";}
    $rows=DB::rows("SELECT name,sku,category,brand,price,cost_price,stock,min_stock,unit,description FROM products WHERE $where ORDER BY category,name LIMIT 50000",$p);
    
    if($fmt==='pdf'){
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Produtos</title>';
        echo '<style>body{font-family:Arial,sans-serif;font-size:11px}table{width:100%;border-collapse:collapse}th{background:#1a6cf6;color:#fff;padding:6px 8px;text-align:left}td{padding:5px 8px;border-bottom:1px solid #eee}.badge{padding:2px 6px;border-radius:9px;font-size:10px;font-weight:700}.ok{background:#dcfce7;color:#166534}.no{background:#fee2e2;color:#991b1b}@media print{@page{size:landscape}}</style>';
        echo '</head><body>';
        echo '<h2 style="color:#1a6cf6;margin-bottom:4px">📦 Relatório de Produtos</h2>';
        echo '<p style="color:#666;margin-bottom:12px;font-size:11px">'.date('d/m/Y H:i').' — '.count($rows).' produto(s)</p>';
        echo '<table><tr><th>Nome</th><th>SKU</th><th>Categoria</th><th>Marca</th><th>Preço Venda</th><th>Custo</th><th>Estoque</th><th>Un</th></tr>';
        foreach($rows as $r){
            $inStock=(int)($r['stock']??0)>0;
            echo '<tr>';
            echo '<td>'.htmlspecialchars($r['name']).'</td>';
            echo '<td>'.htmlspecialchars($r['sku']??'').'</td>';
            echo '<td>'.htmlspecialchars($r['category']??'').'</td>';
            echo '<td>'.htmlspecialchars($r['brand']??'').'</td>';
            echo '<td style="text-align:right">'.($r['price']?'R$ '.number_format((float)$r['price'],2,',','.'):'–').'</td>';
            echo '<td style="text-align:right">'.($r['cost_price']?'R$ '.number_format((float)$r['cost_price'],2,',','.'):'–').'</td>';
            echo '<td style="text-align:center"><span class="badge '.($inStock?'ok':'no').'">'.(int)($r['stock']??0).'</span></td>';
            echo '<td>'.htmlspecialchars($r['unit']??'un').'</td>';
            echo '</tr>';
        }
        echo '</table><script>window.print();</script></body></html>';
        exit;
    }
    
    // Excel (CSV com BOM para abrir no Excel)
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="produtos_'.date('Ymd_Hi').'.csv"');
    $out=fopen('php://output','w');
    fprintf($out,chr(0xEF).chr(0xBB).chr(0xBF)); // BOM UTF-8
    fputcsv($out,['Nome','SKU','Categoria','Marca','Preço Venda','Preço Custo','Estoque','Estoque Mín','Unidade','Descrição'],';');
    foreach($rows as $r){
        fputcsv($out,[
            $r['name']??'',$r['sku']??'',$r['category']??'',$r['brand']??'',
            $r['price']?number_format((float)$r['price'],2,',','.'):0,
            $r['cost_price']?number_format((float)$r['cost_price'],2,',','.'):0,
            (int)($r['stock']??0),(int)($r['min_stock']??0),$r['unit']??'un',$r['description']??''
        ],';');
    }
    fclose($out);exit;
});

// ═══════════════════════════════════════════════════════════
// LEADS
// ═══════════════════════════════════════════════════════════
$router->get('/api/leads', function(Request $req) {
    $page     = (int)$req->get('page', 1);
    $perPage  = min(max((int)$req->get('per_page', 50), 1), 500);
    $search   = trim($req->get('search', ''));
    $status   = $req->get('status', '');
    $cidade   = $req->get('cidade', '');
    $categoria= $req->get('categoria', '');
    $fonte    = $req->get('fonte', '');
    $dataDE   = $req->get('data_de', '');
    $dataATE  = $req->get('data_ate', '');
    $avMin    = $req->get('avaliacao_min', '');
    $where    = ['company_id=?'];
    $params   = [companyId()];
    if ($search) {
        $where[] = '(nome LIKE ? OR telefone LIKE ? OR email LIKE ? OR cidade LIKE ?)';
        $s = "%{$search}%";
        array_push($params, $s, $s, $s, $s);
    }
    if ($status)    { $where[] = 'status=?';                $params[] = $status; }
    if ($cidade)    { $where[] = 'cidade LIKE ?';           $params[] = "%{$cidade}%"; }
    if ($categoria) { $where[] = 'categoria LIKE ?';        $params[] = "%{$categoria}%"; }
    if ($fonte)     { $where[] = 'fonte=?';                 $params[] = $fonte; }
    if ($dataDE)    { $where[] = 'DATE(created_at) >= ?';   $params[] = $dataDE; }
    if ($dataATE)   { $where[] = 'DATE(created_at) <= ?';   $params[] = $dataATE; }
    if ($avMin !== '') { $where[] = 'avaliacao >= ?';       $params[] = (float)$avMin; }
    $somenteBusca = $req->get('somente_busca', '');
    if ($somenteBusca === '1') { $where[] = 'session_id IS NOT NULL AND session_id != ""'; }
    $sessionFilter = trim($req->get('session_id', ''));
    if ($sessionFilter) { $where[] = 'session_id=?'; $params[] = $sessionFilter; }
    $sql = 'SELECT * FROM leads WHERE '.implode(' AND ', $where).' ORDER BY created_at DESC';
    Response::paginated(DB::paginate($sql, $params, $page, $perPage));
}, $A);

$router->post('/api/leads', function(Request $req) {
    $nome = trim($req->get('nome',''));
    if (!$nome) Response::error('Nome é obrigatório.', 422);
    $id = DB::insert('leads', [
        'company_id'       => companyId(),
        'nome'             => $nome,
        'telefone'         => $req->get('telefone') ?: null,
        'email'            => $req->get('email') ?: null,
        'website'          => $req->get('website') ?: null,
        'endereco'         => $req->get('endereco') ?: null,
        'numero'           => $req->get('numero') ?: null,
        'bairro'           => $req->get('bairro') ?: null,
        'complemento'      => $req->get('complemento') ?: null,
        'cep'              => $req->get('cep') ?: null,
        'cidade'           => $req->get('cidade') ?: null,
        'estado'           => $req->get('estado') ?: null,
        'categoria'        => $req->get('categoria') ?: null,
        'descricao'        => $req->get('descricao') ?: null,
        'fonte'            => $req->get('fonte', 'manual'),
        'avaliacao'        => $req->get('avaliacao') !== null ? (float)$req->get('avaliacao') : null,
        'total_avaliacoes' => (int)$req->get('total_avaliacoes', 0),
        'status'           => $req->get('status', 'novo'),
        'notas'            => $req->get('notas') ?: null,
    ]);
    Response::ok(DB::row('SELECT * FROM leads WHERE id=?', [$id]), 'Contato criado.');
}, $A);

$router->put('/api/leads/{id}', function(Request $req) {
    $id = (int)($_GET['id'] ?? 0);
    if (!DB::row('SELECT id FROM leads WHERE id=? AND company_id=?', [$id, companyId()]))
        Response::notFound('Contato não encontrado.');
    $allowed = ['nome','telefone','email','website','endereco','numero','bairro','complemento','cep','cidade','estado',
                'categoria','descricao','fonte','avaliacao','total_avaliacoes','status','notas'];
    $data = array_filter($req->only($allowed), fn($v) => $v !== null && $v !== false);
    if (empty($data)) Response::error('Nenhum campo para atualizar.');
    DB::update('leads', $data, 'id=? AND company_id=?', [$id, companyId()]);
    Response::ok(DB::row('SELECT * FROM leads WHERE id=?', [$id]), 'Contato atualizado.');
}, $A);

$router->delete('/api/leads/{id}', function(Request $req) {
    $id = (int)($_GET['id'] ?? 0);
    $n  = DB::del('leads', 'id=? AND company_id=?', [$id, companyId()]);
    if (!$n) Response::notFound('Contato não encontrado.');
    Response::ok(null, 'Contato excluído.');
}, $A);

$router->post('/api/leads/bulk-delete', function(Request $req) {
    $ids = (array)($req->body['ids'] ?? []);
    if (empty($ids)) Response::error('Nenhum contato selecionado.');
    $cid = companyId();
    $deleted = 0;
    foreach ($ids as $id) {
        $id = (int)$id;
        if ($id > 0) {
            $deleted += DB::del('leads', 'id=? AND company_id=?', [$id, $cid]);
        }
    }
    Response::ok(['deleted' => $deleted], "$deleted contato(s) excluído(s).");
}, $A);

// ── Geocodificar leads sem coordenadas ─────────────────────────────────────────
$router->get('/api/leads/geocode-missing', function(Request $req) {
    $cid = companyId();
    $leads = DB::rows("SELECT id,nome,endereco,bairro,cidade,estado FROM leads WHERE company_id=? AND lat IS NULL AND (cidade IS NOT NULL AND cidade!='') ORDER BY id LIMIT 50", [$cid]);
    if (empty($leads)) Response::ok(['geocoded'=>0,'total_missing'=>0], 'Nenhum lead para geocodificar.');
    $geocoded = 0; $errors = 0;
    foreach ($leads as $i => $lead) {
        $parts = array_filter([$lead['endereco'], $lead['bairro'], $lead['cidade'], $lead['estado']]);
        $q = implode(', ', $parts);
        if (!$q) continue;
        $url = 'https://nominatim.openstreetmap.org/search?' . http_build_query(['q'=>$q,'format'=>'json','limit'=>1,'countrycodes'=>'br']);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>10, CURLOPT_SSL_VERIFYPEER=>false, CURLOPT_USERAGENT=>'ZapCRM-Geocoder/1.0']);
        $body = curl_exec($ch); curl_close($ch);
        $res = json_decode($body ?: '[]', true);
        if (!empty($res[0]['lat']) && !empty($res[0]['lon'])) {
            DB::update('leads', ['lat'=>(float)$res[0]['lat'], 'lng'=>(float)$res[0]['lon']], 'id=?', [$lead['id']]);
            $geocoded++;
        } else { $errors++; }
        if ($i < count($leads) - 1) usleep(1100000); // 1.1s delay — Nominatim rate limit
    }
    $totalMissing = (int)DB::val("SELECT COUNT(*) FROM leads WHERE company_id=? AND lat IS NULL AND (cidade IS NOT NULL AND cidade!='')", [$cid]);
    Response::ok(['geocoded'=>$geocoded,'errors'=>$errors,'total_missing'=>$totalMissing]);
}, $A);

// ── Sessões de busca de leads ─────────────────────────────────────────────────
$router->get('/api/leads/sessions', function(Request $req) {
    $rows = DB::rows('SELECT * FROM lead_search_sessions WHERE company_id=? ORDER BY updated_at DESC LIMIT 20', [companyId()]);
    Response::ok($rows);
}, $A);

$router->delete('/api/leads/sessions/{session_id}', function(Request $req) {
    $sid = $_GET['session_id'] ?? '';
    if (!$sid) Response::error('session_id obrigatório.');
    $n = DB::del('lead_search_sessions', 'session_id=? AND company_id=?', [$sid, companyId()]);
    if (!$n) Response::notFound('Sessão não encontrada.');
    Response::ok(null, 'Sessão removida.');
}, $A);

$router->post('/api/leads/import-to-broadcast/{bid}', function(Request $req) {
    $bid = (int)($_GET['bid'] ?? 0);
    $bc  = DB::row('SELECT * FROM broadcast_lists WHERE id=? AND company_id=?', [$bid, companyId()]);
    if (!$bc) Response::notFound('Lista de transmissão não encontrada.');
    $ids = (array)($req->body['ids'] ?? $req->get('ids', []));
    if (empty($ids)) Response::error('Nenhum contato selecionado.');
    $cid = companyId(); $added = 0; $skipped = 0;
    foreach ($ids as $lid) {
        $lead = DB::row('SELECT * FROM leads WHERE id=? AND company_id=?', [(int)$lid, $cid]);
        if (!$lead || !$lead['telefone']) { $skipped++; continue; }
        if (DB::row('SELECT id FROM broadcast_contacts WHERE broadcast_id=? AND phone=?', [$bid, $lead['telefone']])) {
            $skipped++; continue;
        }
        DB::insert('broadcast_contacts', [
            'broadcast_id' => $bid,
            'company_id'   => $cid,
            'phone'        => $lead['telefone'],
            'name'         => $lead['nome'],
            'email'        => $lead['email'] ?: null,
            'status'       => 'pending',
        ]);
        DB::update('leads', ['status' => 'contatado'], 'id=?', [(int)$lid]);
        $added++;
    }
    DB::run('UPDATE broadcast_lists SET total_contacts=(SELECT COUNT(*) FROM broadcast_contacts WHERE broadcast_id=?) WHERE id=?', [$bid, $bid]);
    Response::ok(['added' => $added, 'skipped' => $skipped], "{$added} contato(s) adicionado(s) à transmissão.");
}, $A);

// ═══════════════════════════════════════════════════════════
// LEAD IMPORT FILE (Análise + Confirmação)
// ═══════════════════════════════════════════════════════════

// Análise do arquivo: retorna headers, preview e sugestões de mapeamento
$router->post('/api/leads/import-file', function(Request $req) {
    if (empty($_FILES['file'])) Response::error('Nenhum arquivo enviado.', 400);
    $file = $_FILES['file'];
    if ($file['error'] !== UPLOAD_ERR_OK) Response::error('Erro no upload: código ' . $file['error'], 400);
    if ($file['size'] > 5 * 1024 * 1024) Response::error('Arquivo muito grande (máx 5MB).', 400);

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['csv', 'txt', 'xlsx', 'xls'])) Response::error('Formato não suportado. Use CSV, TXT ou XLSX.', 415);

    $dest = sys_get_temp_dir() . '/' . uniqid('leadimp_') . '.' . $ext;
    move_uploaded_file($file['tmp_name'], $dest);

    // Ler arquivo
    $rows = [];
    if (in_array($ext, ['xlsx', 'xls']) && class_exists('PhpOffice\PhpSpreadsheet\IOFactory')) {
        try {
            $s = \PhpOffice\PhpSpreadsheet\IOFactory::load($dest)->getActiveSheet();
            $rows = $s->toArray(null, true, true, false);
        } catch (Throwable $ex) { @unlink($dest); Response::error('Erro ao ler arquivo Excel: ' . $ex->getMessage(), 400); }
    } else {
        // CSV/TXT — detectar separador
        $fh = fopen($dest, 'r');
        if (!$fh) { @unlink($dest); Response::error('Erro ao abrir arquivo.', 400); }
        $firstLine = fgets($fh);
        rewind($fh);

        // Detectar separador: vírgula, ponto-vírgula, tab, pipe
        $sepCounts = [
            ',' => substr_count($firstLine, ','),
            ';' => substr_count($firstLine, ';'),
            "\t" => substr_count($firstLine, "\t"),
            '|' => substr_count($firstLine, '|'),
        ];
        arsort($sepCounts);
        $sep = array_key_first($sepCounts);
        if ($sepCounts[$sep] === 0) $sep = ',';

        while (($r = fgetcsv($fh, 0, $sep)) !== false) $rows[] = $r;
        fclose($fh);
    }

    if (count($rows) < 1) { @unlink($dest); Response::error('Arquivo vazio ou formato inválido.', 400); }

    // Detectar se primeira linha é cabeçalho (heurística: se contém números, provavelmente não é)
    $firstRow = $rows[0];
    $hasHeader = true;
    $numericCount = 0;
    foreach ($firstRow as $cell) {
        if (is_numeric(trim((string)($cell ?? '')))) $numericCount++;
    }
    if ($numericCount > count($firstRow) / 2) $hasHeader = false;

    $headers = [];
    $dataRows = [];
    if ($hasHeader) {
        $headers = array_map(function($h) { return trim((string)($h ?? '')); }, $firstRow);
        $dataRows = array_slice($rows, 1);
    } else {
        for ($i = 0; $i < count($firstRow); $i++) $headers[] = 'Col' . ($i + 1);
        $dataRows = $rows;
    }

    // Preview: primeiras 3 linhas de dados
    $preview = [];
    for ($i = 0; $i < min(3, count($dataRows)); $i++) {
        $row = [];
        foreach ($headers as $idx => $h) {
            $row[$h] = trim((string)($dataRows[$i][$idx] ?? ''));
        }
        $preview[] = $row;
    }

    // Sugestão automática de mapeamento (sinônimos ordenados do mais específico ao genérico)
    $camposDestino = [
        'telefone'  => ['telefone', 'whatsapp', 'celular', 'phone', 'mobile', 'fone', 'whats', 'zap', 'cel', 'tel'],
        'email'     => ['email', 'e-mail', 'mail', 'correio'],
        'cidade'    => ['cidade', 'city', 'municipio', 'localidade'],
        'estado'    => ['estado', 'uf', 'state'],
        'bairro'    => ['bairro', 'distrito', 'neighborhood', 'regiao'],
        'endereco'  => ['endereco', 'endereço', 'logradouro', 'address', 'rua'],
        'categoria' => ['categoria', 'segmento', 'ramo', 'atividade', 'setor'],
        'website'   => ['website', 'site', 'homepage', 'url', 'web'],
        'descricao' => ['descricao', 'descrição', 'observacao', 'observação', 'sobre', 'about'],
        'notas'     => ['notas', 'nota', 'comentario', 'comentários', 'anotacao', 'anotação'],
        'nome'      => ['nome', 'name', 'razao', 'empresa', 'estabelecimento', 'fantasia', 'cliente', 'contato'],
    ];
    $ignorar = ['id', 'codigo', 'código', 'cnpj', 'cpf', 'cod', 'inscricao', 'inscricão'];

    $sugestoes = [];
    foreach ($headers as $idx => $header) {
        $hLower = mb_strtolower(trim($header));

        // Verificar se deve ignorar
        $skip = false;
        foreach ($ignorar as $ig) {
            if ($hLower === $ig || preg_match('/\b' . preg_quote($ig, '/') . '\b/u', $hLower)) { $skip = true; break; }
        }
        if ($skip) { $sugestoes[$header] = '(ignorar)'; continue; }

        // Encontrar melhor match: prioriza (1) match no início da string, (2) sinônimo mais longo
        $bestCampo = null;
        $bestLen = 0;
        $bestIsStart = false;
        foreach ($camposDestino as $campo => $sinonimos) {
            foreach ($sinonimos as $sin) {
                $pos = mb_strpos($hLower, $sin);
                if ($pos === false) continue;
                $isStart = ($pos === 0);
                $len = mb_strlen($sin);
                // Match no início da string sempre ganha sobre match no meio
                if ($isStart && !$bestIsStart) {
                    $bestCampo = $campo; $bestLen = $len; $bestIsStart = true;
                } elseif ($isStart === $bestIsStart && $len > $bestLen) {
                    $bestCampo = $campo; $bestLen = $len; $bestIsStart = $isStart;
                }
            }
        }
        $sugestoes[$header] = $bestCampo ?: '(ignorar)';
    }

    // Salvar arquivo temporário para uso posterior na confirmação
    $tmpKey = basename($dest);

    $totalLinhas = count($dataRows);

    Response::ok([
        'headers'     => $headers,
        'preview'     => $preview,
        'sugestoes'   => $sugestoes,
        'total_linhas'=> $totalLinhas,
        'tmp_key'     => $tmpKey,
        'separador'   => $sep ?? null,
        'has_header'  => $hasHeader,
    ]);
}, $A);

// Confirmação da importação: processa arquivo com mapeamento do usuário
$router->post('/api/leads/import-file/confirm', function(Request $req) {
    if (empty($_FILES['file'])) Response::error('Nenhum arquivo enviado.', 400);
    $file = $_FILES['file'];
    if ($file['error'] !== UPLOAD_ERR_OK) Response::error('Erro no upload.', 400);

    $fonte = trim($req->get('fonte', $_POST['fonte'] ?? ''));
    if (!$fonte) Response::error('Fonte é obrigatória.', 422);

    $mappingJson = $req->get('mapping', $_POST['mapping'] ?? '');
    $mapping = is_string($mappingJson) ? json_decode($mappingJson, true) : $mappingJson;
    if (!$mapping || !is_array($mapping)) Response::error('Mapeamento inválido.', 422);

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $dest = sys_get_temp_dir() . '/' . uniqid('leadconf_') . '.' . $ext;
    move_uploaded_file($file['tmp_name'], $dest);

    // Ler arquivo
    $rows = [];
    if (in_array($ext, ['xlsx', 'xls']) && class_exists('PhpOffice\PhpSpreadsheet\IOFactory')) {
        try {
            $s = \PhpOffice\PhpSpreadsheet\IOFactory::load($dest)->getActiveSheet();
            $rows = $s->toArray(null, true, true, false);
        } catch (Throwable $ex) { @unlink($dest); Response::error('Erro ao ler Excel.', 400); }
    } else {
        $fh = fopen($dest, 'r');
        if (!$fh) { @unlink($dest); Response::error('Erro ao abrir arquivo.', 400); }
        $firstLine = fgets($fh);
        rewind($fh);
        $sepCounts = [',' => substr_count($firstLine, ','), ';' => substr_count($firstLine, ';'), "\t" => substr_count($firstLine, "\t"), '|' => substr_count($firstLine, '|')];
        arsort($sepCounts);
        $sep = array_key_first($sepCounts);
        if ($sepCounts[$sep] === 0) $sep = ',';
        while (($r = fgetcsv($fh, 0, $sep)) !== false) $rows[] = $r;
        fclose($fh);
    }
    @unlink($dest);

    if (count($rows) < 2) Response::error('Arquivo sem dados.', 400);

    // Detectar se primeira linha é cabeçalho
    $firstRow = $rows[0];
    $numericCount = 0;
    foreach ($firstRow as $cell) {
        if (is_numeric(trim((string)($cell ?? '')))) $numericCount++;
    }
    $hasHeader = !($numericCount > count($firstRow) / 2);

    $headers = [];
    $dataRows = [];
    if ($hasHeader) {
        $headers = array_map(function($h) { return trim((string)($h ?? '')); }, $firstRow);
        $dataRows = array_slice($rows, 1);
    } else {
        for ($i = 0; $i < count($firstRow); $i++) $headers[] = 'Col' . ($i + 1);
        $dataRows = $rows;
    }

    // Construir mapeamento: coluna_index => campo_destino
    $colMap = [];
    foreach ($mapping as $headerName => $campo) {
        if ($campo === '(ignorar)' || !$campo) continue;
        $idx = array_search($headerName, $headers);
        if ($idx !== false) $colMap[$idx] = $campo;
    }

    $cid = companyId();
    $imported = 0; $skipped = 0; $errors = 0;

    foreach ($dataRows as $i => $row) {
        if (!array_filter($row, function($v) { return trim((string)($v ?? '')) !== ''; })) continue;

        $data = [];
        foreach ($colMap as $idx => $campo) {
            $val = trim((string)($row[$idx] ?? ''));
            $data[$campo] = $val;
        }

        $nome = $data['nome'] ?? '';
        $telefone = preg_replace('/[\s\-\(\)\.\+]/', '', $data['telefone'] ?? '');

        // Ignorar linhas sem nome E sem telefone
        if (!$nome && !$telefone) { $errors++; continue; }

        // Verificar duplicata por telefone
        if ($telefone) {
            $existing = DB::row('SELECT id FROM leads WHERE company_id=? AND telefone=? AND telefone!="" LIMIT 1', [$cid, $telefone]);
            if ($existing) { $skipped++; continue; }
        }

        try {
            DB::insert('leads', [
                'company_id'       => $cid,
                'nome'             => $nome ?: null,
                'telefone'         => $telefone ?: null,
                'email'            => ($data['email'] ?? '') ?: null,
                'website'          => ($data['website'] ?? '') ?: null,
                'endereco'         => ($data['endereco'] ?? '') ?: null,
                'bairro'           => ($data['bairro'] ?? '') ?: null,
                'cidade'           => ($data['cidade'] ?? '') ?: null,
                'estado'           => ($data['estado'] ?? '') ?: null,
                'categoria'        => ($data['categoria'] ?? '') ?: null,
                'descricao'        => ($data['descricao'] ?? '') ?: null,
                'notas'            => ($data['notas'] ?? '') ?: null,
                'fonte'            => $fonte,
                'status'           => 'coletado',
            ]);
            $imported++;
        } catch (Throwable) {
            $errors++;
        }
    }

    Response::ok([
        'total_importados' => $imported,
        'total_pulados'    => $skipped,
        'total_erros'      => $errors,
        'fonte'            => $fonte,
    ], "{$imported} contato(s) importado(s).");
}, $A);

// ═══════════════════════════════════════════════════════════
// LEAD HISTORICOS
// ═══════════════════════════════════════════════════════════
$router->get('/api/leads/{id}/historicos', function(Request $req) {
    $lid = (int)($_GET['id'] ?? 0);
    if (!DB::row('SELECT id FROM leads WHERE id=? AND company_id=?', [$lid, companyId()]))
        Response::notFound('Contato não encontrado.');
    $rows = DB::rows(
        "SELECT h.*, u.name as user_name FROM lead_historicos h LEFT JOIN users u ON u.id=h.created_by WHERE h.lead_id=? AND h.company_id=? ORDER BY h.created_at DESC",
        [$lid, companyId()]
    );
    Response::ok($rows);
}, $A);

$router->post('/api/leads/{id}/historicos', function(Request $req) {
    $lid = (int)($_GET['id'] ?? 0);
    if (!DB::row('SELECT id FROM leads WHERE id=? AND company_id=?', [$lid, companyId()]))
        Response::notFound('Contato não encontrado.');
    $desc = trim($req->get('descricao', ''));
    if (!$desc) Response::error('Descrição é obrigatória.', 422);
    $tipo = $req->get('tipo', 'nota');
    $id = DB::insert('lead_historicos', [
        'company_id' => companyId(),
        'lead_id'    => $lid,
        'tipo'       => $tipo,
        'descricao'  => $desc,
        'created_by' => userId(),
    ]);
    Response::ok(DB::row('SELECT * FROM lead_historicos WHERE id=?', [$id]), 'Histórico adicionado.', 201);
}, $A);

$router->delete('/api/leads/{id}/historicos/{hid}', function(Request $req) {
    $lid = (int)($_GET['id'] ?? 0);
    $hid = (int)($_GET['hid'] ?? 0);
    $n = DB::del('lead_historicos', 'id=? AND lead_id=? AND company_id=?', [$hid, $lid, companyId()]);
    if (!$n) Response::notFound('Histórico não encontrado.');
    Response::ok(null, 'Histórico excluído.');
}, $A);

// Agendar contato para um lead (cria schedule vinculado)
$router->post('/api/leads/{id}/agendar', function(Request $req) {
    $lid = (int)($_GET['id'] ?? 0);
    $lead = DB::row('SELECT * FROM leads WHERE id=? AND company_id=?', [$lid, companyId()]);
    if (!$lead) Response::notFound('Contato não encontrado.');
    $title = trim($req->get('title', ''));
    $schedAt = trim($req->get('scheduled_at', ''));
    if (!$title || !$schedAt) Response::error('Título e data são obrigatórios.', 422);
    $id = DB::insert('schedules', [
        'company_id'   => companyId(),
        'title'        => $title,
        'description'  => trim($req->get('description', '')) ?: 'Contato: ' . $lead['nome'],
        'type'         => $req->get('type', 'followup'),
        'scheduled_at' => $schedAt,
        'status'       => 'pending',
        'created_by'   => userId(),
    ]);
    // Registra no historico do lead
    DB::insert('lead_historicos', [
        'company_id' => companyId(),
        'lead_id'    => $lid,
        'tipo'       => 'outro',
        'descricao'  => 'Agendamento criado: ' . $title . ' em ' . $schedAt,
        'created_by' => userId(),
    ]);
    Response::ok(['schedule_id' => $id], 'Contato agendado.', 201);
}, $A);

// Listar agendamentos de um lead
$router->get('/api/leads/{id}/agendamentos', function(Request $req) {
    $lid = (int)($_GET['id'] ?? 0);
    $lead = DB::row('SELECT * FROM leads WHERE id=? AND company_id=?', [$lid, companyId()]);
    if (!$lead) Response::notFound('Contato não encontrado.');
    $nome = $lead['nome'];
    $rows = DB::rows(
        "SELECT * FROM schedules WHERE company_id=? AND (description LIKE ? OR title LIKE ?) AND status IN ('pending','sent') ORDER BY scheduled_at",
        [companyId(), "%Contato: {$nome}%", "%{$nome}%"]
    );
    Response::ok($rows);
}, $A);

// ═══════════════════════════════════════════════════════════
// WHATSAPP — VERIFICAÇÃO, GERAÇÃO IA, INICIAR ATENDIMENTO
// ═══════════════════════════════════════════════════════════

// Verifica se número é WhatsApp (via Z-API ou heurística)
$router->post('/api/leads/check-whatsapp', function(Request $req) {
    $phone = preg_replace('/\D/', '', trim($req->get('phone', '')));
    if (!$phone) Response::error('Telefone obrigatório.', 422);

    $leadId = (int)$req->get('lead_id', 0);

    // Verifica cache (se já checou nas últimas 24h)
    if ($leadId) {
        $lead = DB::row('SELECT whatsapp_verified, whatsapp_checked_at, whatsapp_jid FROM leads WHERE id=? AND company_id=?', [$leadId, companyId()]);
        if ($lead && $lead['whatsapp_checked_at'] && strtotime($lead['whatsapp_checked_at']) > time() - 86400) {
            Response::ok([
                'phone'    => $phone,
                'verified' => (bool)$lead['whatsapp_verified'],
                'jid'      => $lead['whatsapp_jid'],
                'cached'   => true,
            ]);
        }
    }

    // Tenta verificar via Z-API (pega o primeiro terminal ativo)
    $terminal = DB::row("SELECT * FROM terminals WHERE company_id=? AND active=1 AND status='connected' LIMIT 1", [companyId()]);
    $verified = null;
    $jid = null;

    if ($terminal) {
        try {
            $zapi = new ZapiService($terminal);
            $r = $zapi->post('/phone-exists', ['phone' => $phone]);
            if (isset($r['exists'])) {
                $verified = (bool)$r['exists'];
                $jid = $r['jid'] ?? null;
            }
        } catch (Throwable) {}
    }

    // Salva resultado no lead
    if ($leadId) {
        $upd = ['whatsapp_checked_at' => date('Y-m-d H:i:s')];
        if ($verified !== null) {
            $upd['whatsapp_verified'] = $verified ? 1 : 0;
            $upd['whatsapp_jid'] = $jid;
        }
        DB::update('leads', $upd, 'id=? AND company_id=?', [$leadId, companyId()]);
    }

    Response::ok([
        'phone'    => $phone,
        'verified' => $verified,
        'jid'      => $jid,
        'status'   => $verified === true ? 'whatsapp' : ($verified === false ? 'no_whatsapp' : 'unverified'),
        'cached'   => false,
    ]);
}, $A);

// Gera mensagem WhatsApp com IA (Claude)
$router->post('/api/ia/gerar-mensagem-whatsapp', function(Request $req) {
    $nome      = trim($req->get('prospect_nome', ''));
    $categoria = trim($req->get('prospect_categoria', ''));
    $cidade    = trim($req->get('prospect_cidade', ''));
    $assunto   = trim($req->get('assunto', ''));
    $tom       = $req->get('tom', 'amigavel');
    $remetente = trim($req->get('remetente', ''));

    if (!$assunto) Response::error('Assunto é obrigatório.', 422);

    $tons = ['formal' => 'formal e profissional', 'amigavel' => 'amigável e cordial', 'comercial' => 'direto e comercial'];
    $tomDesc = $tons[$tom] ?? 'amigável e cordial';

    $prompt = "Gere uma mensagem de WhatsApp em português brasileiro para iniciar contato comercial com o prospect '{$nome}'";
    if ($categoria) $prompt .= ", da categoria '{$categoria}'";
    if ($cidade)    $prompt .= ", localizado em '{$cidade}'";
    $prompt .= ". Assunto: '{$assunto}'. Tom: {$tomDesc}.";
    $prompt .= " A mensagem deve ter no máximo 200 palavras, ser natural para WhatsApp, incluir saudação, proposta de valor breve e CTA.";
    if ($remetente) $prompt .= " NÃO inclua assinatura no final — o remetente '{$remetente}' será adicionado automaticamente.";
    $prompt .= " Não use markdown, negrito, itálico ou formatação especial. Retorne apenas o texto da mensagem.";

    $claude = new ClaudeService();
    $key = env('CLAUDE_API_KEY', '');
    if (!$key) Response::error('API Key da IA não configurada.', 500);

    // Chama a API Claude diretamente para ter mais controle
    $body = [
        'model'      => env('CLAUDE_MODEL', 'claude-sonnet-4-20250514'),
        'max_tokens' => 300,
        'temperature'=> 0.7,
        'messages'   => [['role' => 'user', 'content' => $prompt]],
    ];
    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($body),
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'x-api-key: ' . $key,
            'anthropic-version: 2023-06-01',
        ],
        CURLOPT_TIMEOUT => 30,
    ]);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($err) Response::error('Erro ao comunicar com IA: ' . $err, 502);

    $data = json_decode($resp, true);
    $mensagem = $data['content'][0]['text'] ?? null;
    if (!$mensagem) Response::error('IA não retornou mensagem.', 502);

    Response::ok(['mensagem' => trim($mensagem)]);
}, $A);

// Envia mensagem WhatsApp e cria atendimento (conversa)
$router->post('/api/leads/iniciar-whatsapp', function(Request $req) {
    $leadId  = (int)$req->get('lead_id', 0);
    $mensagem = trim($req->get('mensagem', ''));

    if (!$leadId || !$mensagem) Response::error('Lead e mensagem são obrigatórios.', 422);

    $lead = DB::row('SELECT * FROM leads WHERE id=? AND company_id=?', [$leadId, companyId()]);
    if (!$lead) Response::notFound('Lead não encontrado.');

    $phone = preg_replace('/\D/', '', $lead['telefone'] ?? '');
    if (!$phone) Response::error('Lead não possui telefone.', 422);

    // Busca terminal ativo
    $terminal = DB::row("SELECT * FROM terminals WHERE company_id=? AND active=1 AND status='connected' LIMIT 1", [companyId()]);
    if (!$terminal) Response::error('Nenhum terminal WhatsApp conectado.', 400);

    // Envia mensagem via Z-API
    $zapi = new ZapiService($terminal);
    $r = $zapi->sendText($phone, $mensagem);
    if (($r['_code'] ?? 500) >= 300) {
        Response::error('Falha ao enviar mensagem no WhatsApp.', 502, $r);
    }

    // Busca ou cria contato na tabela contacts
    $contact = DB::row("SELECT * FROM contacts WHERE company_id=? AND phone=? AND deleted_at IS NULL LIMIT 1", [companyId(), $phone]);
    if (!$contact) {
        $contactId = DB::insert('contacts', [
            'phone'  => $phone,
            'name'   => $lead['nome'],
            'email'  => $lead['email'] ?? null,
            'source' => 'prospeccao',
        ]);
    } else {
        $contactId = $contact['id'];
    }

    // Cria conversa (atendimento)
    $protocol = 'WA' . date('ymd') . str_pad(rand(0, 9999), 4, '0', STR_PAD_LEFT);
    $convId = DB::insert('conversations', [
        'company_id'  => companyId(),
        'contact_id'  => $contactId,
        'terminal_id' => $terminal['id'],
        'protocol'    => $protocol,
        'status'      => 'open',
        'mode'        => 'human',
        'channel'     => 'whatsapp',
        'assigned_to' => userId() ?: null,
        'intent'      => 'prospeccao',
    ]);

    // Insere mensagem inicial
    DB::insert('messages', [
        'company_id'      => companyId(),
        'conversation_id' => $convId,
        'contact_id'      => $contactId,
        'origin'          => 'agent',
        'type'            => 'text',
        'content'         => $mensagem,
        'content_text'    => $mensagem,
        'sent_at'         => date('Y-m-d H:i:s'),
    ]);

    // Atualiza contato
    DB::run("UPDATE contacts SET last_message=?, last_message_at=NOW() WHERE id=?", [$mensagem, $contactId]);

    // Atualiza lead
    DB::update('leads', ['status' => 'contatado'], 'id=? AND company_id=?', [$leadId, companyId()]);

    // Registra no historico do lead
    DB::insert('lead_historicos', [
        'company_id' => companyId(),
        'lead_id'    => $leadId,
        'tipo'       => 'whatsapp',
        'descricao'  => 'Conversa WhatsApp iniciada. Mensagem enviada via prospecção.',
        'created_by' => userId(),
    ]);

    Response::ok([
        'conversation_id' => $convId,
        'protocol'        => $protocol,
        'contact_id'      => $contactId,
    ], 'Mensagem enviada e atendimento criado.');
}, $A);

// ── Limite diário de envios em massa ─────────────────────────────────────────
$router->get('/api/leads/limite-massa-hoje', function(Request $req) {
    $hoje = date('Y-m-d');
    $cid  = companyId();
    // Busca terminal ativo para pegar limites configurados
    $terminal = DB::row("SELECT * FROM terminals WHERE company_id=? AND active=1 AND status='connected' LIMIT 1", [$cid]);
    $limiteDia     = (int)($terminal['limite_massa_por_dia'] ?? 40);
    $limiteDisparo = (int)($terminal['limite_massa_por_envio'] ?? 40);
    $intervalo     = (int)($terminal['intervalo_segundos'] ?? 3);
    // Soma envios do log de hoje
    $enviados = (int)DB::val(
        "SELECT COALESCE(SUM(quantidade),0) FROM envios_massa_log WHERE company_id=? AND data_envio=?",
        [$cid, $hoje]
    );
    Response::ok([
        'enviados_hoje'  => $enviados,
        'limite'         => $limiteDia,
        'limite_disparo' => $limiteDisparo,
        'intervalo'      => $intervalo,
        'restantes'      => max(0, $limiteDia - $enviados),
    ]);
}, $A);

$router->dispatch($req);


// ── UPLOAD DE ARQUIVO ─────────────────────────────────────────
if($METHOD==='POST'&&route('POST','/api/conversations/{id}/upload',$URI,$params)){
    requireAuth();
    $id=(int)$params['id'];
    $cv=DB::row("SELECT * FROM conversations WHERE id=? AND company_id=?",[$id,cid()]);
    if(!$cv) no();
    if(!isset($_FILES['file'])||$_FILES['file']['error']!==UPLOAD_ERR_OK)
        err('Arquivo não recebido. Erro: '.($_FILES['file']['error']??'none'),400);

    $file=$_FILES['file'];
    $type=body('type','document');
    $filename=body('filename',$file['name']);
    $mime=$file['type']??'application/octet-stream';

    // Salva arquivo
    $dir=__DIR__.'/storage/uploads/';
    if(!is_dir($dir))@mkdir($dir,0755,true);
    $ext=strtolower(pathinfo($filename,PATHINFO_EXTENSION))?:'bin';
    $newName=uniqid('up_',true).'.'.$ext;
    if(!move_uploaded_file($file['tmp_name'],$dir.$newName))
        err('Falha ao salvar arquivo no servidor.',500);

    $appUrl=rtrim(env('APP_URL','https://'.$_SERVER['HTTP_HOST']),'/');
    $mediaUrl=$appUrl.'/storage/uploads/'.$newName;
    $localPath=$dir.$newName;

    // Transcrição/descrição com Claude
    $transcription='';
    $claudeKey=env('CLAUDE_API_KEY','');
    if($claudeKey && in_array($type,['image','audio'])){
        $b64=base64_encode(file_get_contents($localPath));
        if($type==='image'){
            // Detecta mime real da imagem
            $imgMime=str_contains($mime,'png')?'image/png':(str_contains($mime,'gif')?'image/gif':(str_contains($mime,'webp')?'image/webp':'image/jpeg'));
            $payload=['model'=>env('CLAUDE_MODEL','claude-sonnet-4-20250514'),'max_tokens'=>200,'messages'=>[
                ['role'=>'user','content'=>[
                    ['type'=>'image','source'=>['type'=>'base64','media_type'=>$imgMime,'data'=>$b64]],
                    ['type'=>'text','text'=>'Descreva esta imagem em 1-2 frases em português do Brasil.']
                ]]
            ]];
        } else { // audio
            // Claude não transcreve áudio diretamente, usa whisper-like approach
            // Por ora salva sem transcrição e avisa
            $transcription='[Áudio recebido - transcrição via IA não disponível nesta versão]';
        }
        if($type==='image'){
            $ch=curl_init('https://api.anthropic.com/v1/messages');
            curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
                CURLOPT_POSTFIELDS=>json_encode($payload),
                CURLOPT_HTTPHEADER=>['Content-Type: application/json','x-api-key: '.$claudeKey,'anthropic-version: 2023-06-01'],
                CURLOPT_TIMEOUT=>30]);
            $resp=json_decode(curl_exec($ch),true);curl_close($ch);
            $transcription=$resp['content'][0]['text']??'';
        }
    }

    // Envia pelo Z-API
    $contact=DB::row("SELECT * FROM contacts WHERE id=?",[$cv['contact_id']]);
    $terminal=$cv['terminal_id']?DB::row("SELECT * FROM terminals WHERE id=?",[$cv['terminal_id']]):null;
    $zapiOk=false;
    if($terminal&&$contact){
        $zapiBase='https://api.z-api.io/instances/'.$terminal['zapi_instance'].'/token/'.$terminal['zapi_token'];
        $hdrs=['Content-Type: application/json','Client-Token: '.($terminal['zapi_client_token']??'')];
        $payload=match($type){
            'image'=>['phone'=>$contact['phone'],'image'=>$mediaUrl,'caption'=>$transcription?'🤖 '.$transcription:''],
            'audio'=>['phone'=>$contact['phone'],'audio'=>$mediaUrl],
            'document'=>['phone'=>$contact['phone'],'document'=>$mediaUrl,'fileName'=>$filename],
            default=>['phone'=>$contact['phone'],'message'=>$filename],
        };
        $ep=match($type){'image'=>'/send-image','audio'=>'/send-audio','document'=>'/send-document/pdf',default=>'/send-text'};
        $ch=curl_init($zapiBase.$ep);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
            CURLOPT_POSTFIELDS=>json_encode($payload),CURLOPT_HTTPHEADER=>$hdrs,
            CURLOPT_TIMEOUT=>20,CURLOPT_SSL_VERIFYPEER=>false]);
        $zapiResp=json_decode(curl_exec($ch),true);
        $zapiCode=curl_getinfo($ch,CURLINFO_HTTP_CODE);
        curl_close($ch);
        $zapiOk=$zapiCode<300;
    }

    // Salva no banco
    $contentText=$transcription?:$filename;
    DB::ins('messages',['company_id'=>cid(),'conversation_id'=>$id,'contact_id'=>$cv['contact_id'],
        'origin'=>'agent','type'=>$type,'content'=>$contentText,'content_text'=>$contentText,
        'media_url'=>$mediaUrl,'sent_at'=>date('Y-m-d H:i:s')]);
    DB::run("UPDATE conversations SET updated_at=NOW() WHERE id=?",[$id]);

    $msg=$zapiOk?'Enviado com sucesso!':'Salvo localmente (Z-API não confirmou envio)';
    if($transcription) $msg.=' | Descrição: '.mb_substr($transcription,0,80);
    ok(['media_url'=>$mediaUrl,'transcription'=>$transcription,'zapi_ok'=>$zapiOk],$msg);
}





// ── IMPORTAÇÃO EM LOTES ───────────────────────────────────────
$router->post('/api/products/import-batch', function(Request $req){
    $products=$req->body['products']??[];
    $updateExisting=$req->body['update_existing']??true;
    if(!$products) Response::error('Nenhum produto enviado.',400);
    $cid=companyId();
    $imported=0;$updated=0;$errors=[];
    foreach($products as $i=>$p){
        try{
            $nm=trim($p['name']??'');
            if(!$nm){$errors[]="Linha ".($i+1).": nome vazio";continue;}
            $sku=trim($p['sku']??'');
            // Verifica se já existe
            $existing=null;
            if($sku&&$updateExisting){
                $existing=DB::row("SELECT id FROM products WHERE company_id=? AND sku=? AND deleted_at IS NULL",[$cid,$sku]);
            }
            if(!$existing&&$updateExisting){
                $existing=DB::row("SELECT id FROM products WHERE company_id=? AND name=? AND deleted_at IS NULL",[$cid,$nm]);
            }
            // Limpa preços brasileiros: "R$ 1.234,56" -> 1234.56
            $cleanPrice=function($v){
                $v=preg_replace('/R\$\s*/','',trim((string)$v));
                $v=str_replace('.','',str_replace(',','.',$v));
                return is_numeric($v)?(float)$v:null;
            };
            $data=[
                'name'=>mb_substr($nm,0,300),
                'sku'=>$sku?:null,
                'category'=>mb_substr(trim($p['category']??''),0,100)?:null,
                'brand'=>mb_substr(trim($p['brand']??''),0,100)?:null,
                'price'=>$cleanPrice($p['price']??''),
                'cost_price'=>$cleanPrice($p['cost_price']??''),
                'stock'=>max(0,(int)($p['stock']??0)),
                'min_stock'=>max(0,(int)($p['min_stock']??0)),
                'unit'=>trim($p['unit']??'un')?:'un',
                'description'=>mb_substr(trim($p['description']??''),0,500)?:null,
                'images'=>'[]',
            ];
            if($existing){
                DB::update('products',$data,"id=? AND company_id=?",[$existing['id'],$cid]);
                $updated++;
            }else{
                $data['source']='import';
                DB::insert('products',$data);
                $imported++;
            }
        }catch(Throwable $ex){
            $errors[]="Linha ".($i+1).": ".$ex->getMessage();
        }
    }
    Response::ok(['imported'=>$imported,'updated'=>$updated,'errors'=>$errors]);
});

// ── REAJUSTE DE PREÇOS ────────────────────────────────────────
$router->post('/api/products/reajuste', function(Request $req){
    $ids=$req->body['ids']??[];
    $pct=(float)($req->body['percentual']??0);
    if(!$ids||!$pct) Response::error('IDs e percentual obrigatórios.',400);
    if(abs($pct)>100) Response::error('Percentual máximo: 100%',400);
    $cid=companyId();
    $factor=1+($pct/100);
    $placeholders=implode(',',array_fill(0,count($ids),'?'));
    $params=array_merge([$factor,$cid],$ids);
    $n=DB::run("UPDATE products SET price=ROUND(price*?,2) WHERE company_id=? AND id IN ($placeholders) AND deleted_at IS NULL AND price IS NOT NULL",$params)->rowCount();
    Response::ok(['updated'=>$n]);
});

// ── LIMPAR ESTOQUE ────────────────────────────────────────────
$router->post('/api/products/clear', function(Request $req){
    $cid=companyId();
    $n=DB::run("UPDATE products SET deleted_at=NOW() WHERE company_id=? AND deleted_at IS NULL",[$cid])->rowCount();
    Response::ok(['deleted'=>$n]);
});

err('Rota não encontrada: '.$METHOD.' '.$URI, 404);
