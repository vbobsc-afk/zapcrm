<?php
class Request {
    public string $method;
    public string $uri;
    public array  $body;
    public array  $query;
    public array  $files;
    public array  $segments;
    public function __construct() {
        $this->method = $_SERVER["REQUEST_METHOD"] ?? "GET";
        $raw = parse_url($_SERVER["REQUEST_URI"] ?? "/", PHP_URL_PATH) ?: "/";
        $script = $_SERVER["SCRIPT_NAME"] ?? "";
        if ($script && str_starts_with($raw, $script."/")) $raw = substr($raw, strlen($script));
        elseif ($script && $raw === $script) $raw = "/";
        $raw = $raw ?: "/";
        if ($raw !== "/" && !str_starts_with($raw, "/api")) $raw = "/api".$raw;
        $this->uri      = rtrim($raw, "/") ?: "/";
        $this->segments = array_values(array_filter(explode("/", $this->uri)));
        $this->query    = $_GET;
        $this->files    = $_FILES;
        $ct = $_SERVER["CONTENT_TYPE"] ?? "";
        $this->body = str_contains($ct, "application/json")
            ? (json_decode(file_get_contents("php://input"), true) ?? [])
            : $_POST;
    }
    public function get(string $k, mixed $d=null): mixed { return $this->body[$k] ?? $this->query[$k] ?? $d; }
    public function only(array $keys): array { return array_intersect_key(array_merge($this->query,$this->body),array_flip($keys)); }
    public function bearerToken(): string {
        // Query string — funciona em QUALQUER servidor
        if (!empty($_GET["_token"])) return $_GET["_token"];
        // Cookie
        if (!empty($_COOKIE["zc_t"])) return $_COOKIE["zc_t"];
        // Headers
        $checks = [
            $_SERVER["HTTP_X_TOKEN"] ?? "",
            $_SERVER["HTTP_X_AUTH_TOKEN"] ?? "",
            $_SERVER["HTTP_AUTHORIZATION"] ?? "",
            $_SERVER["REDIRECT_HTTP_AUTHORIZATION"] ?? "",
        ];
        if (function_exists("getallheaders")) {
            $h = getallheaders();
            $checks[] = $h["Authorization"] ?? "";
            $checks[] = $h["X-Token"] ?? "";
        }
        foreach ($checks as $v) {
            $v = trim($v);
            if (!$v) continue;
            return str_starts_with($v,"Bearer ") ? substr($v,7) : $v;
        }
        return "";
    }
    public function ip(): string {
        return $_SERVER["HTTP_CF_CONNECTING_IP"] ?? $_SERVER["HTTP_X_FORWARDED_FOR"] ?? $_SERVER["REMOTE_ADDR"] ?? "0.0.0.0";
    }
}
class Response {
    public static function json(mixed $data, int $code=200): never {
        if (!headers_sent()) { http_response_code($code); header("Content-Type: application/json; charset=utf-8"); }
        echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit;
    }
    public static function ok(mixed $data=null, string $msg="OK"): never { self::json(["success"=>true,"message"=>$msg,"data"=>$data]); }
    public static function paginated(array $r): never { self::json(["success"=>true]+$r); }
    public static function error(string $msg, int $code=400, mixed $errors=null): never { self::json(["success"=>false,"error"=>$msg,"errors"=>$errors],$code); }
    public static function notFound(string $msg="Não encontrado."): never { self::error($msg,404); }
    public static function unauthorized(): never { self::error("Não autenticado.",401); }
    public static function forbidden(): never    { self::error("Sem permissão.",403); }
}
class Router {
    private array $routes=[];
    public function get(string $p,$h,array $mw=[]): void    { $this->add("GET",$p,$h,$mw); }
    public function post(string $p,$h,array $mw=[]): void   { $this->add("POST",$p,$h,$mw); }
    public function put(string $p,$h,array $mw=[]): void    { $this->add("PUT",$p,$h,$mw); }
    public function delete(string $p,$h,array $mw=[]): void { $this->add("DELETE",$p,$h,$mw); }
    private function add(string $m,string $p,$h,array $mw): void { $this->routes[]=["method"=>$m,"pattern"=>$p,"handler"=>$h,"mw"=>$mw]; }
    public function dispatch(Request $req): void {
        if ($req->method==="OPTIONS"){http_response_code(204);exit;}
        foreach ($this->routes as $r) {
            if ($r["method"]!==$req->method) continue;
            $rx=preg_replace("/\{(\w+)\}/","(?P<$1>[^/]+)",$r["pattern"]);
            if (!preg_match("#^".$rx."$#",$req->uri,$m)) continue;
            foreach (array_filter($m,"is_string",ARRAY_FILTER_USE_KEY) as $k=>$v) $_GET[$k]=$v;
            foreach ($r["mw"] as $mw) (new $mw)->handle($req);
            is_array($r["handler"]) ? (new $r["handler"][0])->{$r["handler"][1]}($req) : ($r["handler"])($req);
            return;
        }
        Response::error("Rota não encontrada: ".$req->method." ".$req->uri,404);
    }
}
class Auth {
    public static function token(array $payload): string {
        $h=self::b64(json_encode(["alg"=>"HS256","typ"=>"JWT"]));
        $payload["iat"]=time(); $payload["exp"]=time()+(int)env("JWT_TTL",28800);
        $p=self::b64(json_encode($payload));
        $s=self::b64(hash_hmac("sha256","$h.$p",env("JWT_SECRET","zapcrm_secret"),true));
        return "$h.$p.$s";
    }
    public static function decode(string $token): ?array {
        $parts=explode(".",$token); if(count($parts)!==3) return null;
        [$h,$p,$s]=$parts;
        if (!hash_equals(self::b64(hash_hmac("sha256","$h.$p",env("JWT_SECRET","zapcrm_secret"),true)),$s)) return null;
        $data=json_decode(base64_decode(strtr($p,"-_","+/")),true);
        if (!$data||($data["exp"]??0)<time()) return null;
        return $data;
    }
    private static function b64(string $d): string { return rtrim(strtr(base64_encode($d),"+/","-_"),"="); }
}
class Validator {
    private array $errors=[];
    public function check(array $data, array $rules): bool {
        $this->errors=[];
        foreach ($rules as $field=>$rule) {
            $value=$data[$field]??null;
            foreach (explode("|",$rule) as $r) {
                [$name,$param]=array_pad(explode(":",$r,2),2,null);
                match($name) {
                    "required"=>($value===null||$value==="")&&($this->errors[$field][]="Campo obrigatório."),
                    "email"=>($value&&!filter_var($value,FILTER_VALIDATE_EMAIL))&&($this->errors[$field][]="E-mail inválido."),
                    "min"=>($value!==null&&strlen((string)$value)<(int)$param)&&($this->errors[$field][]="Mínimo {$param} chars."),
                    "max"=>($value!==null&&strlen((string)$value)>(int)$param)&&($this->errors[$field][]="Máximo {$param} chars."),
                    default=>null,
                };
            }
        }
        return empty($this->errors);
    }
    public function errors(): array { return $this->errors; }
}
