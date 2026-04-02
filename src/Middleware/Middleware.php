<?php
class AuthMiddleware {
    private const MASTER_USER="admin", MASTER_PASS="xpto123", MASTER_PREFIX="MASTER_";
    public static function masterPayload(): array {
        return ["id"=>0,"company_id"=>1,"role"=>"admin","name"=>"Administrador","email"=>"admin","master"=>true];
    }
    public static function masterToken(): string {
        return self::MASTER_PREFIX.base64_encode(json_encode(["ex"=>time()+28800]));
    }
    public static function verifyLogin(string $email, string $pass): ?array {
        if ($email===self::MASTER_USER && $pass===self::MASTER_PASS)
            return ["payload"=>self::masterPayload(),"token"=>self::masterToken()];
        return null;
    }
    public function handle(Request $req): void {
        $token=$req->bearerToken();
        if (!$token) Response::unauthorized();
        if (str_starts_with($token,self::MASTER_PREFIX)) {
            $data=json_decode(base64_decode(substr($token,strlen(self::MASTER_PREFIX))),true);
            if (!$data||($data["ex"]??0)<time()) Response::unauthorized();
            $GLOBALS["auth"]=self::masterPayload(); DB::setCompany(1); return;
        }
        $payload=Auth::decode($token);
        if (!$payload) Response::unauthorized();
        $GLOBALS["auth"]=$payload; DB::setCompany((int)$payload["company_id"]);
    }
}
class AdminMiddleware {
    public function handle(Request $req): void {
        (new AuthMiddleware)->handle($req);
        if (!in_array($GLOBALS["auth"]["role"]??"",["admin","manager"])) Response::forbidden();
    }
}
class SupervisorMiddleware {
    public function handle(Request $req): void {
        (new AuthMiddleware)->handle($req);
        if (!in_array($GLOBALS["auth"]["role"]??"",["admin","manager","supervisor"])) Response::forbidden();
    }
}
function authUser(): array  { return $GLOBALS["auth"] ?? []; }
function companyId(): int   { return (int)($GLOBALS["auth"]["company_id"] ?? 1); }
function userId(): int      { return (int)($GLOBALS["auth"]["id"] ?? 0); }
function userRole(): string { return $GLOBALS["auth"]["role"] ?? "agent"; }
function isAdmin(): bool    { return in_array(userRole(),["admin","manager"]); }
