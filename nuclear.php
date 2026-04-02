<?php
/**
 * nuclear.php - Reescreve o zap_backend.php completo do zero
 * Suba para public_html/ e acesse no navegador
 */
ini_set('display_errors',1); error_reporting(E_ALL);
$base = __DIR__;

// Carrega .env
$env = [];
foreach(file($base.'/.env', FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $ln){
    $ln=trim($ln); if(!$ln||$ln[0]==='#') continue;
    $p=strpos($ln,'='); if($p===false) continue;
    $k=trim(substr($ln,0,$p)); $v=trim(substr($ln,$p+1));
    $env[$k]=$v;
}
$g = fn($k,$d='') => $env[$k] ?? $d;

// Testa banco
try {
    $pdo = new PDO("mysql:host={$g('DB_HOST','localhost')};dbname={$g('DB_NAME')};charset=utf8mb4",
        $g('DB_USER'), $g('DB_PASS'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $dbOk = true;
} catch(Exception $e) { $dbOk=false; $dbErr=$e->getMessage(); }

// Escreve o novo zap_backend.php
$newBackend = '<?php
/* ZapCRM zap_backend.php - gerado por nuclear.php */

// ENV
$__env=[];
foreach([__DIR__."/.env"] as $__ef){
    if(!file_exists($__ef))continue;
    foreach(file($__ef,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $__ln){
        $__ln=trim($__ln);if(!$__ln||$__ln[0]==="#")continue;
        $__p=strpos($__ln,"=");if($__p===false)continue;
        $__k=trim(substr($__ln,0,$__p));$__v=trim(substr($__ln,$__p+1));
        $__env[$__k]=$__v;
    }
}
function env(string $k,mixed $d=null):mixed{
    global $__env;
    $v=$__env[$k]??getenv($k);
    return($v!==false&&$v!==null&&$v!=="")? $v:$d;
}

// HEADERS
header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET,POST,PUT,DELETE,OPTIONS");
header("Access-Control-Allow-Headers: Content-Type,Authorization,X-Token,X-Auth-Token");
if($_SERVER["REQUEST_METHOD"]==="OPTIONS"){http_response_code(204);exit;}

// ERROR HANDLER
set_exception_handler(function(Throwable $e):void{
    if(!headers_sent()){http_response_code(500);header("Content-Type: application/json");}
    echo json_encode(["success"=>false,"error"=>$e->getMessage(),"line"=>$e->getFile().":".$e->getLine()]);
    exit;
});

// DB
class DB{
    private static ?PDO $c=null;
    private static int $cid=1;
    static function cn():PDO{
        if(self::$c)return self::$c;
        self::$c=new PDO("mysql:host=".env("DB_HOST","localhost").";dbname=".env("DB_NAME").";charset=utf8mb4",
            env("DB_USER"),env("DB_PASS"),
            [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
        return self::$c;
    }
    static function setCompany(int $id):void{self::$cid=$id;}
    static function getCompany():int{return self::$cid;}
    static function run(string $sql,array $p=[]):PDOStatement{$st=self::cn()->prepare($sql);$st->execute($p);return $st;}
    static function rows(string $s,array $p=[]):array{return self::run($s,$p)->fetchAll();}
    static function row(string $s,array $p=[]):?array{$r=self::run($s,$p)->fetch();return $r?:null;}
    static function val(string $s,array $p=[]):mixed{return self::run($s,$p)->fetchColumn();}
    static function ins(string $t,array $d):int{
        try{$c=self::run("SHOW COLUMNS FROM `$t` LIKE \"company_id\"")->fetch();if($c&&!isset($d["company_id"]))$d["company_id"]=self::$cid;}catch(Throwable){}
        $cols=implode(",",array_map(fn($c)=>"`$c`",array_keys($d)));
        $vals=implode(",",array_fill(0,count($d),"?"));
        self::run("INSERT INTO `$t` ($cols) VALUES ($vals)",array_values($d));
        return(int)self::cn()->lastInsertId();
    }
    static function upd(string $t,array $d,string $w,array $wp=[]):int{
        if(!$d)return 0;
        $set=implode(",",array_map(fn($c)=>"`$c`=?",array_keys($d)));
        return self::run("UPDATE `$t` SET $set WHERE $w",array_merge(array_values($d),$wp))->rowCount();
    }
    static function soft(string $t,string $w,array $wp=[]):int{
        return self::upd($t,["deleted_at"=>date("Y-m-d H:i:s")],$w,$wp);
    }
    static function page(string $sql,array $p,int $pg,int $pp=25):array{
        $total=(int)self::val("SELECT COUNT(*) FROM ($sql) _t",$p);
        $off=($pg-1)*$pp;
        return["data"=>self::rows("$sql LIMIT $pp OFFSET $off",$p),"total"=>$total,"per_page"=>$pp,"page"=>$pg,"pages"=>max(1,(int)ceil($total/$pp))];
    }
}

// RESPONSE
function jout(mixed $d,int $c=200):never{
    if(!headers_sent()){http_response_code($c);header("Content-Type: application/json; charset=utf-8");}
    echo json_encode($d,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;
}
function ok(mixed $d=null,string $m="OK",int $c=200):never{jout(["success"=>true,"message"=>$m,"data"=>$d],$c);}
function paged(array $r):never{jout(["success"=>true]+$r);}
function err(string $m,int $c=400,mixed $e=null):never{jout(["success"=>false,"error"=>$m,"errors"=>$e],$c);}
function no(string $m="Não encontrado."):never{err($m,404);}
function unauth():never{err("Não autenticado.",401);}
function noperm():never{err("Sem permissão.",403);}

// AUTH - SEM LOGIN (temporário)
$GLOBALS["auth"]=["id"=>0,"company_id"=>1,"role"=>"admin","name"=>"Administrador","email"=>"admin"];
DB::setCompany(1);
function authUser():array{return $GLOBALS["auth"]??[];}
function companyId():int{return(int)($GLOBALS["auth"]["company_id"]??1);}
function userId():int{return(int)($GLOBALS["auth"]["id"]??0);}
function userRole():string{return $GLOBALS["auth"]["role"]??"admin";}

// TOKEN - aceita qualquer token
function getToken():string{
    if(!empty($_GET["_token"]))return $_GET["_token"];
    if(!empty($_COOKIE["zc_t"]))return $_COOKIE["zc_t"];
    $a=$_SERVER["HTTP_AUTHORIZATION"]??$_SERVER["HTTP_X_TOKEN"]??"";
    if($a)return str_starts_with($a,"Bearer ")?substr($a,7):$a;
    return "";
}

// JWT (para login futuro)
function b64e(string $d):string{return rtrim(strtr(base64_encode($d),"+/","-_"),"=");}
function makeToken(array $p):string{
    $h=b64e(json_encode(["alg"=>"HS256","typ"=>"JWT"]));
    $p["exp"]=time()+28800;
    $pl=b64e(json_encode($p));
    $s=b64e(hash_hmac("sha256","$h.$pl",env("JWT_SECRET","zapcrm"),true));
    return "$h.$pl.$s";
}

// REQUEST
$METHOD=$_SERVER["REQUEST_METHOD"]??"GET";
$URI=parse_url($_SERVER["REQUEST_URI"]??"/",PHP_URL_PATH)?:"/";
$sc=$_SERVER["SCRIPT_NAME"]??"";
if($sc&&str_starts_with($URI,$sc."/"))$URI=substr($URI,strlen($sc));
elseif($sc&&$URI===$sc)$URI="/";
if($URI!=="/"&&!str_starts_with($URI,"/api"))$URI="/api".$URI;
$URI=rtrim($URI,"/")?:"/";

$BODY=[];
$ct=$_SERVER["CONTENT_TYPE"]??"";
if(str_contains($ct,"application/json"))$BODY=json_decode(file_get_contents("php://input"),true)??[];
else $BODY=$_POST;

function body(string $k,mixed $d=null):mixed{global $BODY;return $BODY[$k]??$_GET[$k]??$d;}
function only(array $ks):array{global $BODY;return array_intersect_key(array_merge($_GET,$BODY),array_flip($ks));}
function route(string $pat,string $uri,array &$pm):bool{
    $rx=preg_replace("/\{(\w+)\}/","(?P<$1>[^/]+)",$pat);
    if(!preg_match("#^".$rx."$#",$uri,$m))return false;
    $pm=array_filter($m,"is_string",ARRAY_FILTER_USE_KEY);return true;
}
$pm=[];

// ── PING ─────────────────────────────────────────────────────
if($METHOD==="GET"&&($URI==="/api/ping"||$URI==="/api")){
    ok(["status"=>"ok","uri"=>$URI,"db"=>(bool)DB::val("SELECT 1"),"php"=>PHP_VERSION]);
}

// ── LOGIN ─────────────────────────────────────────────────────
if($METHOD==="POST"&&$URI==="/api/auth/login"){
    $email=strtolower(trim(body("email","")));
    $pass=body("password","");
    if(in_array($email,["admin","admin@zapcrm.com"])&&$pass==="xpto123"){
        ok(["token"=>"ZAP_MASTER_".bin2hex(random_bytes(8)),
            "user"=>["id"=>0,"company_id"=>1,"role"=>"admin","name"=>"Administrador","email"=>"admin"]],"Login OK.");
    }
    $u=DB::row("SELECT * FROM users WHERE LOWER(email)=? AND deleted_at IS NULL LIMIT 1",[$email]);
    if(!$u)err("Usuário não encontrado.",401);
    if(!($u["active"]??1))err("Inativo.",401);
    if(!password_verify($pass,$u["password_hash"]??""))err("Senha incorreta.",401);
    DB::run("UPDATE users SET last_login_at=NOW() WHERE id=?",[$u["id"]]);
    $tk=makeToken(["id"=>$u["id"],"company_id"=>$u["company_id"],"role"=>$u["role"],"name"=>$u["name"],"email"=>$u["email"]]);
    unset($u["password_hash"],$u["reset_token"]);
    ok(["token"=>$tk,"user"=>$u],"Login OK.");
}

// ── DASHBOARD ────────────────────────────────────────────────
if($METHOD==="GET"&&$URI==="/api/dashboard"){
    $cid=companyId();$td=date("Y-m-d");$wk=date("Y-m-d",strtotime("-7 days"));
    ok(["conversations"=>["open"=>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND status!=\'closed\'",[$cid]),"today"=>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND DATE(created_at)=?",[$cid,$td]),"ai"=>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND mode=\'ai\' AND status!=\'closed\'",[$cid]),"human"=>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND mode=\'human\' AND status!=\'closed\'",[$cid]),"waiting"=>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND status=\'waiting\'",[$cid])],"messages"=>["today"=>DB::val("SELECT COUNT(*) FROM messages WHERE company_id=? AND DATE(created_at)=?",[$cid,$td]),"week"=>DB::val("SELECT COUNT(*) FROM messages WHERE company_id=? AND DATE(created_at)>=?",[$cid,$wk])],"contacts"=>["total"=>DB::val("SELECT COUNT(*) FROM contacts WHERE company_id=? AND deleted_at IS NULL",[$cid]),"new_week"=>DB::val("SELECT COUNT(*) FROM contacts WHERE company_id=? AND DATE(created_at)>=?",[$cid,$wk]),"angry"=>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND intent=\'angry\' AND status!=\'closed\'",[$cid])],"orders"=>["total"=>DB::val("SELECT COUNT(*) FROM orders WHERE company_id=? AND deleted_at IS NULL",[$cid]),"pending"=>DB::val("SELECT COUNT(*) FROM orders WHERE company_id=? AND status=\'pending\'",[$cid]),"in_transit"=>DB::val("SELECT COUNT(*) FROM orders WHERE company_id=? AND status IN (\'shipped\',\'out_for_delivery\')",[$cid]),"delivered"=>DB::val("SELECT COUNT(*) FROM orders WHERE company_id=? AND status=\'delivered\' AND DATE(updated_at)>=?",[$cid,$wk])],"products"=>["total"=>DB::val("SELECT COUNT(*) FROM products WHERE company_id=? AND deleted_at IS NULL AND active=1",[$cid]),"low_stock"=>DB::val("SELECT COUNT(*) FROM products WHERE company_id=? AND stock<=min_stock AND active=1 AND deleted_at IS NULL",[$cid])],"intents_chart"=>DB::rows("SELECT intent,COUNT(*) as total FROM conversations WHERE company_id=? AND DATE(created_at)>=? GROUP BY intent ORDER BY total DESC",[$cid,$wk]),"recent_conversations"=>DB::rows("SELECT cv.id,cv.protocol,cv.status,cv.mode,cv.intent,cv.created_at,ct.name as contact_name,ct.phone,(SELECT content_text FROM messages WHERE conversation_id=cv.id ORDER BY id DESC LIMIT 1) as last_msg FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id WHERE cv.company_id=? AND cv.status!=\'closed\' ORDER BY cv.updated_at DESC LIMIT 8",[$cid]),"schedules_today"=>DB::rows("SELECT s.*,ct.name as contact_name FROM schedules s LEFT JOIN contacts ct ON ct.id=s.contact_id WHERE s.company_id=? AND DATE(s.scheduled_at)=? AND s.status=\'pending\' ORDER BY s.scheduled_at",[$cid,$td]),"notifications_count"=>DB::val("SELECT COUNT(*) FROM notifications WHERE user_id=? AND read_at IS NULL",[userId()])]);
}

// ── CONVERSATIONS ────────────────────────────────────────────
if($METHOD==="GET"&&$URI==="/api/conversations"){$cid=companyId();$st=body("status","open");$mo=body("mode");$sr=body("search");$pg=(int)body("page",1);$w="cv.company_id=?";$p=[$cid];if($st!=="all"){$w.=" AND cv.status=?";$p[]=$st;}if($mo){$w.=" AND cv.mode=?";$p[]=$mo;}if($sr){$w.=" AND (ct.name LIKE ? OR ct.phone LIKE ?)";$p[]="%$sr%";$p[]="%$sr%";}paged(DB::page("SELECT cv.*,ct.name as contact_name,ct.phone,u.name as agent_name,(SELECT content_text FROM messages WHERE conversation_id=cv.id ORDER BY id DESC LIMIT 1) as last_msg,(SELECT created_at FROM messages WHERE conversation_id=cv.id ORDER BY id DESC LIMIT 1) as last_msg_at,(SELECT COUNT(*) FROM messages WHERE conversation_id=cv.id AND origin=\'contact\' AND read_at IS NULL) as unread FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id LEFT JOIN users u ON u.id=cv.assigned_to WHERE $w ORDER BY last_msg_at DESC",$p,$pg,30));}
if($METHOD==="GET"&&route("/api/conversations/{id}",$URI,$pm)){$r=DB::row("SELECT cv.*,ct.name,ct.phone,ct.email,ct.notes,u.name as agent_name FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id LEFT JOIN users u ON u.id=cv.assigned_to WHERE cv.id=? AND cv.company_id=?",[(int)$pm["id"],companyId()]);$r?ok($r):no();}
if($METHOD==="GET"&&route("/api/conversations/{id}/messages",$URI,$pm)){$id=(int)$pm["id"];$pg=(int)body("page",1);$r=DB::page("SELECT * FROM messages WHERE conversation_id=? ORDER BY created_at ASC",[$id],$pg,60);DB::run("UPDATE messages SET read_at=NOW() WHERE conversation_id=? AND origin=\'contact\' AND read_at IS NULL",[$id]);paged($r);}
if($METHOD==="POST"&&route("/api/conversations/{id}/messages",$URI,$pm)){
    $id=(int)$pm["id"];$cv=DB::row("SELECT * FROM conversations WHERE id=? AND company_id=?",[$id,companyId()]);if(!$cv)no();
    $ct=DB::row("SELECT * FROM contacts WHERE id=?",[$cv["contact_id"]]);
    $tm=$cv["terminal_id"]?DB::row("SELECT * FROM terminals WHERE id=?",[$cv["terminal_id"]]):null;
    if(!$tm)err("Terminal não configurado.",400);
    $type=body("type","text");$content=body("content","");$murl=body("media_url","");
    $ep=match($type){"image"=>"/send-image","audio"=>"/send-audio","video"=>"/send-video","document"=>"/send-document/pdf",default=>"/send-text"};
    $pl=match($type){"image"=>["phone"=>$ct["phone"],"image"=>$murl,"caption"=>body("caption","")],"audio"=>["phone"=>$ct["phone"],"audio"=>$murl],"document"=>["phone"=>$ct["phone"],"document"=>$murl,"fileName"=>body("filename","doc.pdf")],default=>["phone"=>$ct["phone"],"message"=>$content]};
    $base="https://api.z-api.io/instances/{$tm["zapi_instance"]}/token/{$tm["zapi_token"]}";
    $ch=curl_init($base.$ep);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($pl),CURLOPT_HTTPHEADER=>["Content-Type: application/json","Client-Token: ".($tm["zapi_client_token"]??"")],CURLOPT_TIMEOUT=>20,CURLOPT_SSL_VERIFYPEER=>false]);$r=curl_exec($ch);$rc=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($rc>=300)err("Falha ao enviar no WhatsApp. HTTP $rc",502);
    DB::ins("messages",["company_id"=>companyId(),"conversation_id"=>$id,"contact_id"=>$ct["id"],"origin"=>"agent","type"=>$type,"content"=>$content?:$murl,"content_text"=>$content,"media_url"=>$murl?:null,"sent_at"=>date("Y-m-d H:i:s")]);
    DB::run("UPDATE contacts SET last_message=?,last_message_at=NOW() WHERE id=?",[$content?:"[$type]",$ct["id"]]);
    ok(null,"Enviada.");
}
if($METHOD==="PUT"&&route("/api/conversations/{id}",$URI,$pm)){
    $id=(int)$pm["id"];$d=array_intersect_key($BODY,array_flip(["status","mode","assigned_to","intent"]));
    if(!$d)err("Nada.");
    if(isset($d["mode"])&&$d["mode"]==="human"){$d["assigned_to"]=userId();$d["status"]="in_progress";$d["mode_changed_at"]=date("Y-m-d H:i:s");}
    if(isset($d["mode"])&&$d["mode"]==="ai"){$d["assigned_to"]=null;$d["status"]="open";$d["mode_changed_at"]=date("Y-m-d H:i:s");}
    DB::upd("conversations",$d,"id=? AND company_id=?",[$id,companyId()]);
    // Limpa campos de encerramento e atualiza timestamps ao mudar modo
    if(isset($d["mode"])){DB::run("UPDATE conversations SET closed_at=NULL,closed_by=NULL,close_reason=NULL,updated_at=NOW() WHERE id=? AND company_id=?",[$id,companyId()]);}
    ok(DB::row("SELECT * FROM conversations WHERE id=?",[$id]));
}
if($METHOD==="POST"&&route("/api/conversations/{id}/close",$URI,$pm)){DB::run("UPDATE conversations SET status=\'closed\',closed_at=NOW() WHERE id=? AND company_id=?",[(int)$pm["id"],companyId()]);ok();}

// ── CONTACTS ────────────────────────────────────────────────
if($METHOD==="GET"&&$URI==="/api/contacts"){$cid=companyId();$sr=body("search");$pg=(int)body("page",1);$w="c.company_id=? AND c.deleted_at IS NULL";$p=[$cid];if($sr){$w.=" AND (c.name LIKE ? OR c.phone LIKE ? OR c.email LIKE ?)";$p[]="%$sr%";$p[]="%$sr%";$p[]="%$sr%";}paged(DB::page("SELECT c.*,u.name as agent_name FROM contacts c LEFT JOIN users u ON u.id=c.assigned_to WHERE $w ORDER BY c.last_message_at DESC",$p,$pg,30));}
if($METHOD==="POST"&&$URI==="/api/contacts"){$ph=preg_replace("/\D/","",body("phone",""));if(strlen($ph)<10)err("Telefone inválido.",422);$ex=DB::row("SELECT id FROM contacts WHERE company_id=? AND phone=? AND deleted_at IS NULL",[companyId(),$ph]);if($ex)err("Contato já existe.",409);ok(["id"=>DB::ins("contacts",["phone"=>$ph,"name"=>body("name"),"email"=>body("email"),"document"=>body("document"),"notes"=>body("notes"),"source"=>"manual"])],"Criado.",201);}
if($METHOD==="GET"&&route("/api/contacts/{id}",$URI,$pm)){$c=DB::row("SELECT * FROM contacts WHERE id=? AND company_id=? AND deleted_at IS NULL",[(int)$pm["id"],companyId()]);if(!$c)no();$c["orders"]=DB::rows("SELECT * FROM orders WHERE customer_phone=? AND company_id=? ORDER BY created_at DESC LIMIT 10",[$c["phone"],companyId()]);ok($c);}
if($METHOD==="PUT"&&route("/api/contacts/{id}",$URI,$pm)){DB::upd("contacts",array_intersect_key($BODY,array_flip(["name","email","document","address","notes","mode","blocked","opt_out"])),"id=? AND company_id=?",[(int)$pm["id"],companyId()]);ok();}
if($METHOD==="DELETE"&&route("/api/contacts/{id}",$URI,$pm)){DB::soft("contacts","id=? AND company_id=?",[(int)$pm["id"],companyId()]);ok();}

// ── PRODUCTS ────────────────────────────────────────────────
if($METHOD==="GET"&&$URI==="/api/products/categories"){$c=DB::rows("SELECT DISTINCT category FROM products WHERE company_id=? AND category IS NOT NULL AND deleted_at IS NULL ORDER BY category",[companyId()]);ok(array_column($c,"category"));}
if($METHOD==="GET"&&$URI==="/api/products/template"){header("Content-Type: text/csv; charset=utf-8");header("Content-Disposition: attachment; filename=\"modelo_produtos.csv\"");echo "\xEF\xBB\xBF";echo "sku,nome,categoria,marca,modelo,preco,estoque,estoque_min,unidade,descricao\nP001,Produto Exemplo,Categoria,Marca,Modelo,99.90,10,2,un,Descrição do produto\n";exit;}
if($METHOD==="POST"&&$URI==="/api/products/import"){
    if(!isset($_FILES["file"]))err("Arquivo não enviado.",400);
    $f=$_FILES["file"];$dest=sys_get_temp_dir()."/".uniqid("p_").basename($f["name"]);
    move_uploaded_file($f["tmp_name"],$dest);
    // Importa CSV/XLS
    $fh=fopen($dest,"r");$rows=[];
    $first=fgets($fh);rewind($fh);
    $sep=substr_count($first,";")>=substr_count($first,",")? ";":",";
    while(($r=fgetcsv($fh,0,$sep))!==false)$rows[]=$r;
    fclose($fh);@unlink($dest);
    if(!$rows){ok(["imported"=>0,"errors"=>["Arquivo vazio"]]);}
    $headers=array_shift($rows);$n=0;$errs=[];
    $get=function(array $nms)use($headers,&$row){
        foreach($headers as $i=>$h){
            $hh=mb_strtolower(preg_replace("/[^a-z0-9]/i","",$h));
            foreach($nms as $nm){if($hh===mb_strtolower(preg_replace("/[^a-z0-9]/i","",$nm)))return trim($row[$i]??"");}
        }return"";
    };
    foreach($rows as $i=>$row){
        $nm=$get(["nome","name","produto","descricao","description"]);
        if(!$nm){$errs[]="L".($i+2).": nome vazio";continue;}
        try{
            DB::ins("products",["sku"=>$get(["sku","codigo","cod"])?:("P".str_pad($i+1,5,"0",STR_PAD_LEFT)),"name"=>mb_substr($nm,0,300),"category"=>$get(["categoria","category","grupo"]),"brand"=>$get(["marca","brand"]),"price"=>(float)preg_replace("/[^0-9.]/","",str_replace(",",".",$get(["preco","price","valor"])))?:null,"stock"=>(int)($get(["estoque","stock","qty","qtd"])?:0),"min_stock"=>(int)($get(["estoque_min","min_stock","minimo"])?:0),"unit"=>$get(["unidade","unit","un"])?:"un","description"=>$get(["descricao","description","obs"]),"images"=>"[]","source"=>"import"]);
            $n++;
        }catch(Throwable $ex){$errs[]="L".($i+2).": ".$ex->getMessage();}
    }
    ok(["imported"=>$n,"errors"=>$errs]);
}
if($METHOD==="GET"&&$URI==="/api/products"){$cid=companyId();$pg=(int)body("page",1);$w="company_id=? AND deleted_at IS NULL";$p=[$cid];$s=body("search");$cat=body("category");$lw=body("low_stock");if($s){$w.=" AND (name LIKE ? OR sku LIKE ? OR brand LIKE ?)";$p[]="%$s%";$p[]="%$s%";$p[]="%$s%";}if($cat){$w.=" AND category=?";$p[]=$cat;}if($lw)$w.=" AND stock<=min_stock AND active=1";$r=DB::page("SELECT * FROM products WHERE $w ORDER BY name",$p,$pg,40);foreach($r["data"] as &$row){$row["images"]=json_decode($row["images"]??"[]",true);}paged($r);}
if($METHOD==="POST"&&$URI==="/api/products"){if(!body("name"))err("Nome obrigatório.");$d=only(["sku","name","description","category","brand","model","unit","price","cost_price","stock","min_stock","weight","dimensions"]);$d["images"]=json_encode($BODY["images"]??[]);$d["source"]="manual";ok(["id"=>DB::ins("products",$d)],"Criado.",201);}
if($METHOD==="PUT"&&route("/api/products/{id}",$URI,$pm)){$d=only(["sku","name","description","category","brand","model","unit","price","cost_price","stock","min_stock","weight","dimensions","active"]);if(isset($BODY["images"]))$d["images"]=json_encode($BODY["images"]);DB::upd("products",$d,"id=? AND company_id=?",[(int)$pm["id"],companyId()]);ok();}
if($METHOD==="DELETE"&&route("/api/products/{id}",$URI,$pm)){DB::soft("products","id=? AND company_id=?",[(int)$pm["id"],companyId()]);ok();}

// ── ORDERS ──────────────────────────────────────────────────
if($METHOD==="GET"&&$URI==="/api/orders/template"){header("Content-Type: text/csv; charset=utf-8");header("Content-Disposition: attachment; filename=\"modelo_pedidos.csv\"");echo "\xEF\xBB\xBF";echo "numero_pedido,cliente,telefone,status,valor,rastreio,transportadora,previsao_entrega\nPED-001,João Silva,5511999998888,enviado,1500.00,BR123,SEDEX,2025-12-25\n";exit;}
if($METHOD==="GET"&&$URI==="/api/orders"){$cid=companyId();$pg=(int)body("page",1);$w="company_id=? AND deleted_at IS NULL";$p=[$cid];$s=body("search");$st=body("status");if($s){$w.=" AND (order_number LIKE ? OR customer_name LIKE ? OR tracking_code LIKE ?)";$p[]="%$s%";$p[]="%$s%";$p[]="%$s%";}if($st){$w.=" AND status=?";$p[]=$st;}paged(DB::page("SELECT * FROM orders WHERE $w ORDER BY created_at DESC",$p,$pg,30));}
if($METHOD==="POST"&&$URI==="/api/orders"){if(!body("order_number"))err("Número obrigatório.");$d=only(["order_number","customer_name","customer_phone","customer_email","status","total_amount","shipping_address","tracking_code","carrier","estimated_delivery","notes"]);$d["customer_phone"]=preg_replace("/\D/","",$d["customer_phone"]??"")?:null;$d["source"]="manual";$id=DB::ins("orders",$d);DB::ins("order_history",["order_id"=>$id,"company_id"=>companyId(),"status"=>$d["status"]??"pending","created_by"=>userId()]);ok(["id"=>$id],"Criado.",201);}
if($METHOD==="GET"&&route("/api/orders/{id}",$URI,$pm)){$o=DB::row("SELECT * FROM orders WHERE id=? AND company_id=?",[(int)$pm["id"],companyId()]);if(!$o)no();$o["history"]=DB::rows("SELECT * FROM order_history WHERE order_id=? ORDER BY created_at DESC",[(int)$pm["id"]]);ok($o);}
if($METHOD==="PUT"&&route("/api/orders/{id}",$URI,$pm)){$id=(int)$pm["id"];$old=DB::row("SELECT status FROM orders WHERE id=?",[$id]);$d=only(["status","tracking_code","carrier","estimated_delivery","notes","customer_name","customer_phone","total_amount","shipping_address"]);DB::upd("orders",$d,"id=? AND company_id=?",[$id,companyId()]);if(isset($d["status"])&&$old&&$d["status"]!==$old["status"])DB::ins("order_history",["order_id"=>$id,"company_id"=>companyId(),"status"=>$d["status"],"created_by"=>userId()]);ok();}
if($METHOD==="DELETE"&&route("/api/orders/{id}",$URI,$pm)){DB::soft("orders","id=? AND company_id=?",[(int)$pm["id"],companyId()]);ok();}

// ── BROADCASTS ──────────────────────────────────────────────
if($METHOD==="GET"&&$URI==="/api/broadcasts"){paged(DB::page("SELECT bl.*,t.name as terminal_name FROM broadcast_lists bl LEFT JOIN terminals t ON t.id=bl.terminal_id WHERE bl.company_id=? ORDER BY bl.created_at DESC",[companyId()],(int)body("page",1),20));}
if($METHOD==="POST"&&$URI==="/api/broadcasts"){if(!body("name")||!body("terminal_id"))err("Dados obrigatórios.");$d=only(["name","description","terminal_id","message_type","message_content","media_url","media_caption","filename","scheduled_at","interval_sec"]);$d["status"]=body("scheduled_at")?"scheduled":"draft";$d["created_by"]=userId();ok(["id"=>DB::ins("broadcast_lists",$d)],"Criada.",201);}
if($METHOD==="GET"&&route("/api/broadcasts/{id}",$URI,$pm)){$b=DB::row("SELECT * FROM broadcast_lists WHERE id=? AND company_id=?",[(int)$pm["id"],companyId()]);if(!$b)no();ok($b);}
if($METHOD==="POST"&&route("/api/broadcasts/{id}/send",$URI,$pm)){DB::run("UPDATE broadcast_lists SET status=\'sending\' WHERE id=? AND company_id=?",[(int)$pm["id"],companyId()]);ok(null,"Enviando.");}
if($METHOD==="POST"&&route("/api/broadcasts/{id}/schedule",$URI,$pm)){$at=body("scheduled_at");if(!$at)err("Data obrigatória.");DB::run("UPDATE broadcast_lists SET status=\'scheduled\',scheduled_at=? WHERE id=? AND company_id=?",[$at,(int)$pm["id"],companyId()]);ok();}
if($METHOD==="POST"&&route("/api/broadcasts/{id}/pause",$URI,$pm)){DB::run("UPDATE broadcast_lists SET status=\'paused\' WHERE id=? AND company_id=?",[(int)$pm["id"],companyId()]);ok();}
if($METHOD==="POST"&&route("/api/broadcasts/{id}/import-contacts",$URI,$pm)){ok(["imported"=>0,"errors"=>["Use o painel para adicionar contatos"]]);}
if($METHOD==="GET"&&route("/api/broadcasts/{id}/contacts",$URI,$pm)){paged(DB::page("SELECT * FROM broadcast_contacts WHERE broadcast_id=? ORDER BY id",[(int)$pm["id"]],(int)body("page",1),50));}

// ── SCHEDULES ───────────────────────────────────────────────
if($METHOD==="GET"&&$URI==="/api/schedules"){$fr=body("from",date("Y-m-d"));$to=body("to",date("Y-m-d",strtotime("+30 days")));ok(DB::rows("SELECT s.*,ct.name as contact_name FROM schedules s LEFT JOIN contacts ct ON ct.id=s.contact_id WHERE s.company_id=? AND DATE(s.scheduled_at) BETWEEN ? AND ? ORDER BY s.scheduled_at",[companyId(),$fr,$to]));}
if($METHOD==="POST"&&$URI==="/api/schedules"){if(!body("title")||!body("scheduled_at"))err("Título e data obrigatórios.");$d=only(["contact_id","terminal_id","title","description","type","scheduled_at","message_content","message_type"]);$d["created_by"]=userId();$d["status"]="pending";ok(["id"=>DB::ins("schedules",$d)],"Agendado.",201);}
if($METHOD==="DELETE"&&route("/api/schedules/{id}",$URI,$pm)){DB::run("UPDATE schedules SET status=\'cancelled\' WHERE id=? AND company_id=?",[(int)$pm["id"],companyId()]);ok();}

// ── AI GUIDELINES ────────────────────────────────────────────
if($METHOD==="GET"&&$URI==="/api/ai-guidelines"){
    $g=DB::row("SELECT * FROM ai_guidelines WHERE company_id=?",[companyId()]);
    if($g && !empty($g["office_hours"])) $g["office_hours"]=json_decode($g["office_hours"],true);
    ok($g);
}
if($METHOD==="POST"&&$URI==="/api/ai-guidelines"){
    $fields=["assistant_name","system_prompt","voice_tone","max_tokens","temperature","detect_intent","auto_transfer","transfer_keywords","greeting_message","farewell_message","out_of_hours_message","check_orders","check_stock","ia_assume_automatico","ia_retoma_inatividade","ia_minutos_retomar","ia_fora_horario","msg_fora_horario","ia_max_mensagens","transferir_intencoes"];
    $d=array_intersect_key($BODY,array_flip($fields));
    if(isset($BODY["office_hours"]))$d["office_hours"]=json_encode($BODY["office_hours"]);
    $ex=DB::val("SELECT COUNT(*) FROM ai_guidelines WHERE company_id=?",[companyId()]);
    $ex?DB::upd("ai_guidelines",$d,"company_id=?",[companyId()]):DB::ins("ai_guidelines",array_merge($d,["company_id"=>companyId()]));
    ok(null,"Salvo.");
}

// ── USERS ───────────────────────────────────────────────────
if($METHOD==="GET"&&$URI==="/api/users"){ok(DB::rows("SELECT id,name,email,role,active,last_login_at FROM users WHERE company_id=? AND deleted_at IS NULL ORDER BY name",[companyId()]));}
if($METHOD==="POST"&&$URI==="/api/users"){$nm=body("name");$em=body("email");$pw=body("password");$rl=body("role");if(!$nm||!$em||!$pw||!$rl)err("Dados obrigatórios.");if(DB::val("SELECT COUNT(*) FROM users WHERE email=? AND company_id=? AND deleted_at IS NULL",[$em,companyId()]))err("E-mail já existe.",409);ok(["id"=>DB::ins("users",["name"=>$nm,"email"=>$em,"password_hash"=>password_hash($pw,PASSWORD_BCRYPT),"role"=>$rl])],"Criado.",201);}
if($METHOD==="PUT"&&route("/api/users/{id}",$URI,$pm)){$d=array_intersect_key($BODY,array_flip(["name","role","active"]));if(!empty($BODY["password"]))$d["password_hash"]=password_hash($BODY["password"],PASSWORD_BCRYPT);DB::upd("users",$d,"id=? AND company_id=?",[(int)$pm["id"],companyId()]);ok();}
if($METHOD==="DELETE"&&route("/api/users/{id}",$URI,$pm)){DB::soft("users","id=? AND company_id=?",[(int)$pm["id"],companyId()]);ok();}

// ── TERMINALS ───────────────────────────────────────────────
if($METHOD==="GET"&&$URI==="/api/terminals"){ok(DB::rows("SELECT id,name,phone_number,zapi_instance,status,daily_msg_count,daily_msg_date,last_status_at,active FROM terminals WHERE company_id=? AND active=1 ORDER BY name",[companyId()]));}
if($METHOD==="POST"&&$URI==="/api/terminals"){if(!body("name")||!body("zapi_instance")||!body("zapi_token"))err("Dados obrigatórios.");$inst=trim(body("zapi_instance"));if(DB::val("SELECT COUNT(*) FROM terminals WHERE company_id=? AND zapi_instance=? AND active=1",[companyId(),$inst]))err("Instance ID já existe.",409);$id=DB::ins("terminals",["name"=>trim(body("name")),"zapi_instance"=>$inst,"zapi_token"=>trim(body("zapi_token")),"zapi_client_token"=>trim(body("zapi_client_token",""))?:null,"status"=>"waiting"]);ok(["id"=>$id],"Criado.",201);}
if($METHOD==="PUT"&&route("/api/terminals/{id}",$URI,$pm)){$d=[];if(body("name"))$d["name"]=body("name");if(body("zapi_token"))$d["zapi_token"]=body("zapi_token");if(!$d)err("Nada.");DB::upd("terminals",$d,"id=? AND company_id=?",[(int)$pm["id"],companyId()]);ok();}
if($METHOD==="DELETE"&&route("/api/terminals/{id}",$URI,$pm)){DB::run("UPDATE terminals SET active=0 WHERE id=? AND company_id=?",[(int)$pm["id"],companyId()]);ok();}
if($METHOD==="GET"&&route("/api/terminals/{id}/status",$URI,$pm)){
    $t=DB::row("SELECT * FROM terminals WHERE id=? AND company_id=?",[(int)$pm["id"],companyId()]);if(!$t)no();
    $ch=curl_init("https://api.z-api.io/instances/{$t["zapi_instance"]}/token/{$t["zapi_token"]}/status");
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>["Client-Token: ".($t["zapi_client_token"]??"")],CURLOPT_TIMEOUT=>10,CURLOPT_SSL_VERIFYPEER=>false]);
    $r=json_decode(curl_exec($ch),true)??[];curl_close($ch);
    $conn=($r["connected"]??false)||($r["status"]??"")==="CONNECTED";
    $s=$conn?"connected":"disconnected";
    DB::run("UPDATE terminals SET status=?,last_status_at=NOW() WHERE id=?",[$s,$t["id"]]);
    ok(["status"=>$s,"raw"=>$r]);
}
if($METHOD==="GET"&&route("/api/terminals/{id}/qrcode",$URI,$pm)){
    $t=DB::row("SELECT * FROM terminals WHERE id=? AND company_id=?",[(int)$pm["id"],companyId()]);if(!$t)no();
    $ch=curl_init("https://api.z-api.io/instances/{$t["zapi_instance"]}/token/{$t["zapi_token"]}/qr-code/image");
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>["Client-Token: ".($t["zapi_client_token"]??"")],CURLOPT_TIMEOUT=>15,CURLOPT_SSL_VERIFYPEER=>false]);
    $r=json_decode(curl_exec($ch),true)??[];curl_close($ch);ok($r);
}
if($METHOD==="POST"&&route("/api/terminals/{id}/setup-webhook",$URI,$pm)){
    $t=DB::row("SELECT * FROM terminals WHERE id=? AND company_id=?",[(int)$pm["id"],companyId()]);if(!$t)no();
    $url=env("APP_URL","https://".$_SERVER["HTTP_HOST"])."/webhook?i=".$t["zapi_instance"];
    $ch=curl_init("https://api.z-api.io/instances/{$t["zapi_instance"]}/token/{$t["zapi_token"]}/update-webhook-received");
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode(["webhookReceived"=>$url]),CURLOPT_HTTPHEADER=>["Content-Type: application/json","Client-Token: ".($t["zapi_client_token"]??"")],CURLOPT_TIMEOUT=>10,CURLOPT_SSL_VERIFYPEER=>false]);
    $r=json_decode(curl_exec($ch),true)??[];curl_close($ch);
    ok(["webhook_url"=>$url,"result"=>$r]);
}
if($METHOD==="POST"&&route("/api/terminals/{id}/disconnect",$URI,$pm)){
    $t=DB::row("SELECT * FROM terminals WHERE id=? AND company_id=?",[(int)$pm["id"],companyId()]);if(!$t)no();
    $ch=curl_init("https://api.z-api.io/instances/{$t["zapi_instance"]}/token/{$t["zapi_token"]}/disconnect");
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>"{}",CURLOPT_HTTPHEADER=>["Content-Type: application/json","Client-Token: ".($t["zapi_client_token"]??"")],CURLOPT_TIMEOUT=>10,CURLOPT_SSL_VERIFYPEER=>false]);
    curl_exec($ch);curl_close($ch);
    DB::run("UPDATE terminals SET status=\"disconnected\",last_status_at=NOW() WHERE id=?",[$t["id"]]);
    ok(null,"Desconectado.");
}

// ── NOTIFICATIONS ────────────────────────────────────────────
if($METHOD==="GET"&&$URI==="/api/notifications"){ok(DB::rows("SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 50",[userId()]));}
if($METHOD==="POST"&&$URI==="/api/notifications/read-all"){DB::run("UPDATE notifications SET read_at=NOW() WHERE user_id=? AND read_at IS NULL",[userId()]);ok();}

// ── QUICK REPLIES ────────────────────────────────────────────
if($METHOD==="GET"&&$URI==="/api/quick-replies"){ok(DB::rows("SELECT * FROM quick_replies WHERE company_id=? AND active=1 ORDER BY shortcut",[companyId()]));}

// ── AI CONTEXT (para webhook) ─────────────────────────────────
if($METHOD==="GET"&&$URI==="/api/ai-context"){
    $cid=companyId();
    $products=DB::rows("SELECT name,sku,category,brand,price,stock,unit,description FROM products WHERE company_id=? AND active=1 AND deleted_at IS NULL AND stock>0 ORDER BY name LIMIT 80",[$cid]);
    ok(["products"=>$products]);
}

// ── UPLOAD DE ARQUIVO ─────────────────────────────────────────
if($METHOD==="POST"&&route("/api/conversations/{id}/upload",$URI,$pm)){
    $id=(int)$pm["id"];
    $cv=DB::row("SELECT * FROM conversations WHERE id=? AND company_id=?",[$id,companyId()]);if(!$cv)no();
    if(!isset($_FILES["file"])||$_FILES["file"]["error"]!==UPLOAD_ERR_OK)err("Arquivo não recebido.",400);
    $file=$_FILES["file"];$type=body("type","document");$filename=body("filename",$file["name"]);
    $dir=__DIR__."/storage/uploads/";if(!is_dir($dir))@mkdir($dir,0755,true);
    $ext=strtolower(pathinfo($filename,PATHINFO_EXTENSION))?:"bin";
    $newName=uniqid("up_",true).".".$ext;
    if(!move_uploaded_file($file["tmp_name"],$dir.$newName))err("Falha ao salvar.",500);
    $appUrl=rtrim(env("APP_URL","https://".$_SERVER["HTTP_HOST"]),"/");
    $mediaUrl=$appUrl."/storage/uploads/".$newName;
    // Descrição de imagem com Claude
    $transcription="";
    if($type==="image"&&($ck=env("CLAUDE_API_KEY",""))){
        $b64=base64_encode(file_get_contents($dir.$newName));
        $mime=str_contains($file["type"]??"","png")?"image/png":"image/jpeg";
        $ch=curl_init("https://api.anthropic.com/v1/messages");
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode(["model"=>env("CLAUDE_MODEL","claude-sonnet-4-20250514"),"max_tokens"=>150,"messages"=>[["role"=>"user","content">[["type"=>"image","source"=>["type"=>"base64","media_type"=>$mime,"data"=>$b64]],["type"=>"text","text"=>"Descreva esta imagem em 1 frase em português."]]]]]),CURLOPT_HTTPHEADER=>["Content-Type: application/json","x-api-key: ".$ck,"anthropic-version: 2023-06-01"],CURLOPT_TIMEOUT=>20]);
        $r=json_decode(curl_exec($ch),true);curl_close($ch);
        $transcription=$r["content"][0]["text"]??"";
    }
    // Envia pelo Z-API
    $ct=DB::row("SELECT * FROM contacts WHERE id=?",[$cv["contact_id"]]);
    $tm=$cv["terminal_id"]?DB::row("SELECT * FROM terminals WHERE id=?",[$cv["terminal_id"]]):null;
    if($tm&&$ct){
        $base2="https://api.z-api.io/instances/{$tm["zapi_instance"]}/token/{$tm["zapi_token"]}";
        $ep2=match($type){"image"=>"/send-image","audio"=>"/send-audio","document"=>"/send-document/pdf",default=>"/send-text"};
        $pl2=match($type){"image"=>["phone"=>$ct["phone"],"image"=>$mediaUrl,"caption"=>$transcription?:""],"audio"=>["phone"=>$ct["phone"],"audio"=>$mediaUrl],"document"=>["phone"=>$ct["phone"],"document"=>$mediaUrl,"fileName"=>$filename],default=>["phone"=>$ct["phone"],"message"=>$filename]};
        $ch2=curl_init($base2.$ep2);curl_setopt_array($ch2,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($pl2),CURLOPT_HTTPHEADER=>["Content-Type: application/json","Client-Token: ".($tm["zapi_client_token"]??"")],CURLOPT_TIMEOUT=>15,CURLOPT_SSL_VERIFYPEER=>false]);curl_exec($ch2);curl_close($ch2);
    }
    $txt=$transcription?:$filename;
    DB::ins("messages",["company_id"=>companyId(),"conversation_id"=>$id,"contact_id"=>$cv["contact_id"],"origin"=>"agent","type"=>$type,"content"=>$txt,"content_text"=>$txt,"media_url"=>$mediaUrl,"sent_at"=>date("Y-m-d H:i:s")]);
    ok(["media_url"=>$mediaUrl,"transcription"=>$transcription],"Enviado!");
}

err("Rota não encontrada: ".$METHOD." ".$URI,404);
';

// Salva o novo arquivo
file_put_contents($base.'/zap_backend.php', $newBackend);

// Testa a API
$ch = curl_init('https://'.$_SERVER['HTTP_HOST'].'/zap_backend.php/api/ping');
curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_SSL_VERIFYPEER=>false]);
$resp = curl_exec($ch); $code = curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
$json = json_decode($resp,true);
$apiOk = ($json['success']??false);

// Testa dashboard
$ch2 = curl_init('https://'.$_SERVER['HTTP_HOST'].'/zap_backend.php/api/dashboard?_token=ZAP_MASTER_NOLOGIN');
curl_setopt_array($ch2,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_SSL_VERIFYPEER=>false]);
$resp2=curl_exec($ch2);$code2=curl_getinfo($ch2,CURLINFO_HTTP_CODE);curl_close($ch2);
$json2=json_decode($resp2,true);
$dashOk=($json2['success']??false);

?><!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><title>Nuclear Fix</title>
<style>body{font-family:monospace;background:#0f172a;color:#e2e8f0;padding:24px;font-size:13px}
h1{color:#7dd3fc;margin-bottom:16px;font-size:18px}
.ok{color:#4ade80;font-weight:700}.err{color:#f87171;font-weight:700}
.card{background:#1e293b;border-radius:8px;padding:16px;margin-bottom:12px}
pre{background:#0f172a;padding:10px;border-radius:4px;overflow-x:auto;white-space:pre-wrap;font-size:11px;color:#7dd3fc}
a{display:inline-block;margin-top:12px;padding:12px 28px;background:#059669;color:#fff;border-radius:8px;font-weight:700;text-decoration:none;font-size:14px;font-family:sans-serif}
</style></head><body>
<h1>🔧 Nuclear Fix — ZapCRM</h1>

<div class="card">
<div class="<?=$dbOk?'ok':'err'?>"><?=$dbOk?'✅ Banco: '.htmlspecialchars($g('DB_NAME')).' conectado':'❌ Banco falhou: '.htmlspecialchars($dbErr??'')?></div>
<?php if($dbOk):
    $c=$pdo->query("SELECT COUNT(*) FROM conversations")->fetchColumn();
    $m=$pdo->query("SELECT COUNT(*) FROM messages")->fetchColumn();
    $p=$pdo->query("SELECT COUNT(*) FROM products WHERE deleted_at IS NULL")->fetchColumn();
    echo "<div>Conversas: <b>$c</b> | Mensagens: <b>$m</b> | Produtos: <b>$p</b></div>";
endif;?>
</div>

<div class="card">
<div>✅ zap_backend.php reescrito do zero (<?=strlen($newBackend)?> bytes)</div>
<div class="<?=$apiOk?'ok':'err'?>"><?=$apiOk?'✅ /api/ping OK':'❌ /api/ping falhou (HTTP '.$code.')'?></div>
<div class="<?=$dashOk?'ok':'err'?>"><?=$dashOk?'✅ /api/dashboard OK — banco sendo lido!':'❌ /api/dashboard falhou (HTTP '.$code2.')'?></div>
<?php if(!$dashOk):?><pre><?=htmlspecialchars(substr($resp2,0,500))?></pre><?php endif;?>
</div>

<?php if($dashOk):?>
<div class="card" style="background:#064e3b;border:1px solid #059669">
<div class="ok" style="font-size:15px">✅ TUDO FUNCIONANDO! Sistema restaurado.</div>
<div style="margin-top:6px">Conv abertas: <?=$json2['data']['conversations']['open']??'?'?> | Produtos: <?=$json2['data']['products']['total']??'?'?> | Mensagens hoje: <?=$json2['data']['messages']['today']??'?'?></div>
</div>
<a href="/">🚀 Abrir ZapCRM</a>
<?php endif;?>

<div style="color:#475569;margin-top:16px;font-size:11px">Delete nuclear.php após usar.</div>
</body></html>
