<?php
define("ROOT",    __DIR__ . "/../../");
define("SRC",     __DIR__ . "/");
define("STORAGE", ROOT . "storage/");
date_default_timezone_set("America/Sao_Paulo");
$envFile = ROOT . ".env";
if (file_exists($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if (!$line || $line[0] === "#" || strpos($line,"=")===false) continue;
        [$k,$v] = array_map("trim", explode("=", $line, 2));
        if (!isset($_ENV[$k])) { $_ENV[$k]=$v; putenv("$k=$v"); }
    }
}
function env(string $key, mixed $default=null): mixed {
    $v = $_ENV[$key] ?? getenv($key);
    return ($v!==false && $v!==null && $v!=="") ? $v : $default;
}
set_exception_handler(function(Throwable $e): void {
    error_log("[ERR] ".$e->getMessage()." | ".$e->getFile().":".$e->getLine());
    if (!headers_sent()) { http_response_code(500); header("Content-Type: application/json"); }
    echo json_encode(["success"=>false,"error"=>$e->getMessage(),"line"=>$e->getFile().":".$e->getLine()]);
    exit;
});
