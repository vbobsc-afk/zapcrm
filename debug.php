<?php
/**
 * ZapCRM debug.php - Diagnóstico completo
 * Acesse: https://seudominio.com.br/debug.php
 * REMOVA após resolver o problema!
 */
header('Content-Type: application/json; charset=utf-8');

$out = [];

// 1. PHP
$out['1_php_version'] = PHP_VERSION;
$out['1_php_ok']      = version_compare(PHP_VERSION, '8.0', '>=');

// 2. Extensões
foreach (['pdo','pdo_mysql','curl','json','mbstring'] as $e) {
    $out['2_ext_'.$e] = extension_loaded($e) ? 'OK' : 'FALTANDO';
}

// 3. Servidor
$out['3_REQUEST_URI']   = $_SERVER['REQUEST_URI'] ?? '-';
$out['3_SCRIPT_NAME']   = $_SERVER['SCRIPT_NAME'] ?? '-';
$out['3_PHP_SELF']      = $_SERVER['PHP_SELF'] ?? '-';
$out['3_DOCUMENT_ROOT'] = $_SERVER['DOCUMENT_ROOT'] ?? '-';
$out['3___DIR__']       = __DIR__;
$out['3_mod_rewrite']   = function_exists('apache_get_modules')
    ? (in_array('mod_rewrite', apache_get_modules()) ? 'ATIVO' : 'INATIVO')
    : 'Não detectado (nginx ou cgi)';

// 4. .env
$envPath = __DIR__ . '/.env';
$out['4_env_file']    = file_exists($envPath) ? 'ENCONTRADO' : 'NAO ENCONTRADO - PROBLEMA!';
$out['4_env_readable'] = file_exists($envPath) && is_readable($envPath) ? 'SIM' : 'NAO';

// Carrega .env
if (file_exists($envPath)) {
    foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        if (strpos($line, '=') !== false) {
            [$k, $v] = array_map('trim', explode('=', $line, 2));
            if (!isset($_ENV[$k])) { $_ENV[$k] = $v; putenv("$k=$v"); }
        }
    }
}

$e = fn($k,$d='') => $_ENV[$k] ?? getenv($k) ?: $d;

$out['4_APP_URL']    = $e('APP_URL','NAO DEFINIDO');
$out['4_DB_HOST']    = $e('DB_HOST','NAO DEFINIDO');
$out['4_DB_NAME']    = $e('DB_NAME','NAO DEFINIDO');
$out['4_DB_USER']    = $e('DB_USER','NAO DEFINIDO');
$out['4_DB_PASS_OK'] = !empty($e('DB_PASS')) ? 'DEFINIDO' : 'VAZIO - PROBLEMA!';
$out['4_JWT_OK']     = !empty($e('JWT_SECRET')) ? 'DEFINIDO' : 'VAZIO';

// 5. Banco de dados
try {
    $pdo = new PDO(
        'mysql:host='.$e('DB_HOST','localhost').';dbname='.$e('DB_NAME').';charset=utf8mb4',
        $e('DB_USER'), $e('DB_PASS'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
    );
    $out['5_db_connection'] = 'OK - CONECTADO!';
    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    $out['5_db_tables']       = $tables;
    $out['5_db_tables_count'] = count($tables);
    $required = ['companies','users','contacts','conversations','messages','products','orders','terminals','ai_guidelines'];
    foreach ($required as $t) {
        $out['5_table_'.$t] = in_array($t, $tables) ? 'OK' : 'FALTANDO!';
    }
    $out['5_companies'] = $pdo->query("SELECT id,name,slug FROM companies")->fetchAll();
    $out['5_users']     = $pdo->query("SELECT id,name,email,role FROM users WHERE deleted_at IS NULL")->fetchAll();
} catch (Exception $ex) {
    $out['5_db_connection'] = 'ERRO: ' . $ex->getMessage();
    $out['5_db_hint']       = 'Verifique DB_HOST, DB_NAME, DB_USER e DB_PASS no .env';
}

// 6. Arquivos do sistema
$files = [
    'api.php'                       => __DIR__.'/api.php',
    'webhook.php'                   => __DIR__.'/webhook.php',
    'src/Core/bootstrap.php'        => __DIR__.'/src/Core/bootstrap.php',
    'src/Core/DB.php'               => __DIR__.'/src/Core/DB.php',
    'src/Core/Http.php'             => __DIR__.'/src/Core/Http.php',
    'src/Middleware/Middleware.php'  => __DIR__.'/src/Middleware/Middleware.php',
    'src/Services/ZapiService.php'  => __DIR__.'/src/Services/ZapiService.php',
    'src/Services/ClaudeService.php'=> __DIR__.'/src/Services/ClaudeService.php',
    'src/Services/ImportService.php'=> __DIR__.'/src/Services/ImportService.php',
    'src/Services/BroadcastService.php'=> __DIR__.'/src/Services/BroadcastService.php',
    'storage/logs/'                 => __DIR__.'/storage/logs',
    'storage/uploads/'              => __DIR__.'/storage/uploads',
];
foreach ($files as $label => $path) {
    $out['6_file_'.$label] = file_exists($path) ? 'OK' : 'NAO ENCONTRADO!';
}

// 7. Testa URI parsing simulado
require_once __DIR__ . '/src/Core/bootstrap.php';
require_once __DIR__ . '/src/Core/Http.php';
$req = new Request();
$out['7_uri_parsed']  = $req->uri;
$out['7_uri_method']  = $req->method;
$out['7_bearer_token_present'] = !empty($req->bearerToken()) ? 'SIM' : 'NAO';

// 8. Testa chamada real à API
$appUrl = $e('APP_URL', 'https://'.$_SERVER['HTTP_HOST']);
// Gera token master
$masterToken = 'MASTER_' . base64_encode(json_encode(['u'=>'admin','ts'=>time(),'ex'=>time()+3600]));

// Teste GET /api/users
$ch = curl_init($appUrl.'/api/users');
curl_setopt_array($ch,[
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => ['Authorization: Bearer '.$masterToken, 'Content-Type: application/json'],
    CURLOPT_TIMEOUT        => 8,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_FOLLOWLOCATION => true,
]);
$resp = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err  = curl_error($ch);
curl_close($ch);
$out['8_api_users_url']    = $appUrl.'/api/users';
$out['8_api_users_http']   = $code;
$out['8_api_users_curl_err'] = $err ?: null;
$out['8_api_users_response'] = json_decode($resp, true) ?? substr($resp, 0, 500);

// Teste POST /api/contacts
$ch2 = curl_init($appUrl.'/api/contacts');
curl_setopt_array($ch2,[
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => json_encode(['phone'=>'5511900000001','name'=>'Teste Debug']),
    CURLOPT_HTTPHEADER     => ['Authorization: Bearer '.$masterToken, 'Content-Type: application/json'],
    CURLOPT_TIMEOUT        => 8,
    CURLOPT_SSL_VERIFYPEER => false,
]);
$resp2 = curl_exec($ch2);
$code2 = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
curl_close($ch2);
$out['8_api_post_contacts_http']   = $code2;
$out['8_api_post_contacts_response'] = json_decode($resp2, true) ?? substr($resp2, 0, 500);

// Limpa contato de teste
if (isset($pdo) && $code2 >= 200 && $code2 < 300) {
    $pdo->prepare("DELETE FROM contacts WHERE phone=? AND name='Teste Debug'")->execute(['5511900000001']);
    $out['8_api_post_contacts_cleanup'] = 'Contato de teste removido';
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
