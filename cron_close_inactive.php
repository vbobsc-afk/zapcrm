<?php
/**
 * ZapCRM - cron_close_inactive.php
 * Encerra conversas inativas. Roda via cron a cada 2 min.
 */

// Timezone — DEVE ser igual ao webhook.php
date_default_timezone_set('America/Sao_Paulo');

// Mostra erros
error_reporting(E_ALL);
ini_set('display_errors', '1');

// Log
$LOG_DIR = __DIR__ . '/storage/logs';
if (!is_dir($LOG_DIR)) {
    @mkdir($LOG_DIR, 0755, true);
}
$LOG_FILE = $LOG_DIR . '/cron_inactive.log';

function logMsg($msg) {
    global $LOG_FILE;
    $line = date('Y-m-d H:i:s') . ' ' . $msg . "\n";
    @file_put_contents($LOG_FILE, $line, FILE_APPEND);
    echo $line;
}

logMsg("=== CRON INICIO ===");

// Carrega .env
$envLoaded = false;
$envPaths = array(
    __DIR__ . '/.env',
    __DIR__ . '/env',
    dirname(__DIR__) . '/.env'
);
foreach ($envPaths as $ef) {
    if (!file_exists($ef)) continue;
    $lines = file($ef, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $ln) {
        $ln = trim($ln);
        if (!$ln || $ln[0] === '#') continue;
        $pos = strpos($ln, '=');
        if ($pos === false) continue;
        $k = trim(substr($ln, 0, $pos));
        $v = trim(substr($ln, $pos + 1));
        $_ENV[$k] = $v;
        putenv("$k=$v");
    }
    $envLoaded = true;
    logMsg(".env carregado de: $ef");
    break;
}
if (!$envLoaded) {
    logMsg("ERRO: .env nao encontrado!");
    exit(1);
}

function env($k, $d = null) {
    if (isset($_ENV[$k]) && $_ENV[$k] !== '') return $_ENV[$k];
    $v = getenv($k);
    if ($v !== false && $v !== '') return $v;
    return $d;
}

// Config
$INACTIVITY_MINUTES = intval(env('INACTIVITY_TIMEOUT', '30'));
$MIN_VIDA_MINUTES   = intval(env('MIN_VIDA_CONVERSA', '60')); // nunca encerrar conversa com menos de X min de vida
logMsg("Timeout inatividade: " . $INACTIVITY_MINUTES . " min | Vida minima: " . $MIN_VIDA_MINUTES . " min");

// Conecta banco
try {
    $dsn = 'mysql:host=' . env('DB_HOST', 'localhost') . ';dbname=' . env('DB_NAME') . ';charset=utf8mb4';
    $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASS'), array(
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ));
    $pdo->exec("SET time_zone = '-03:00'");
    logMsg("DB conectado: " . env('DB_NAME') . " | TZ: America/Sao_Paulo (-03:00)");
} catch (Exception $ex) {
    logMsg("ERRO DB: " . $ex->getMessage());
    exit(1);
}

// Auto-migração: cria colunas se não existem
$colCheck = $pdo->prepare("SELECT COUNT(*) as c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");

$colCheck->execute(array('conversations', 'closed_at'));
$r = $colCheck->fetch();
if (intval($r['c']) == 0) {
    try { $pdo->exec("ALTER TABLE conversations ADD COLUMN closed_at DATETIME NULL DEFAULT NULL"); logMsg("Migrou: closed_at"); } catch (Exception $e) { logMsg("Migra: " . $e->getMessage()); }
}

$colCheck->execute(array('conversations', 'closed_by'));
$r = $colCheck->fetch();
if (intval($r['c']) == 0) {
    try { $pdo->exec("ALTER TABLE conversations ADD COLUMN closed_by VARCHAR(50) NULL DEFAULT NULL"); logMsg("Migrou: closed_by"); } catch (Exception $e) { logMsg("Migra: " . $e->getMessage()); }
}

$colCheck->execute(array('conversations', 'close_reason'));
$r = $colCheck->fetch();
if (intval($r['c']) == 0) {
    try { $pdo->exec("ALTER TABLE conversations ADD COLUMN close_reason VARCHAR(50) NULL DEFAULT NULL"); logMsg("Migrou: close_reason"); } catch (Exception $e) { logMsg("Migra: " . $e->getMessage()); }
}

// Horario do servidor
$serverTime = $pdo->query("SELECT NOW() as n")->fetch();
logMsg("Horario DB: " . $serverTime['n']);

// Busca conversas inativas
// Proteção tripla: created_at, reaberto_em E updated_at
// Sem mensagens recentes (NOT EXISTS é mais robusto que HAVING)
$vidaMin = intval($MIN_VIDA_MINUTES);
$inatMin = intval($INACTIVITY_MINUTES);

$stmt = $pdo->prepare("
    SELECT c.id, c.company_id, c.contact_id, c.terminal_id, c.protocol,
           c.mode, c.status, c.updated_at, c.created_at, c.reaberto_em,
           ct.phone, ct.name as contact_name,
           t.zapi_instance, t.zapi_token, t.zapi_client_token,
           (SELECT MAX(m.created_at) FROM messages m
            WHERE m.conversation_id = c.id AND m.origin = 'contact') as last_client_msg,
           (SELECT MAX(m.created_at) FROM messages m
            WHERE m.conversation_id = c.id) as last_any_msg,
           GREATEST(c.created_at, COALESCE(c.reaberto_em, c.created_at), COALESCE(c.updated_at, c.created_at)) as inicio_efetivo
    FROM conversations c
    JOIN contacts ct ON ct.id = c.contact_id
    JOIN terminals t ON t.id = c.terminal_id AND t.active = 1
    WHERE c.status NOT IN ('closed')
      AND c.closed_at IS NULL
      AND GREATEST(
            c.created_at,
            COALESCE(c.reaberto_em, c.created_at),
            COALESCE(c.updated_at, c.created_at)
          ) < DATE_SUB(NOW(), INTERVAL $vidaMin MINUTE)
      AND NOT EXISTS (
            SELECT 1 FROM messages m
            WHERE m.conversation_id = c.id
              AND m.created_at > DATE_SUB(NOW(), INTERVAL $inatMin MINUTE)
          )
    ORDER BY c.updated_at ASC
    LIMIT 50
");
$stmt->execute();
$convs = $stmt->fetchAll();

logMsg("Conversas inativas: " . count($convs));

if (empty($convs)) {
    // Debug: mostra conversas abertas
    $debug = $pdo->query("
        SELECT c.id, c.status, c.closed_at,
               GREATEST(c.created_at, COALESCE(c.reaberto_em, c.created_at), COALESCE(c.updated_at, c.created_at)) as inicio_efetivo,
               TIMESTAMPDIFF(MINUTE, GREATEST(c.created_at, COALESCE(c.reaberto_em, c.created_at), COALESCE(c.updated_at, c.created_at)), NOW()) as vida_efetiva_min,
               c.reaberto_em, c.updated_at,
               (SELECT MAX(m.created_at) FROM messages m WHERE m.conversation_id = c.id) as last_any_msg
        FROM conversations c
        WHERE c.status NOT IN ('closed')
        ORDER BY c.updated_at DESC LIMIT 5
    ")->fetchAll();
    if (!empty($debug)) {
        logMsg("DEBUG - Conversas abertas:");
        foreach ($debug as $d) {
            logMsg("  Conv #" . $d['id'] . " status=" . $d['status']
                . " closed_at=" . ($d['closed_at'] ?: 'null')
                . " inicio=" . $d['inicio_efetivo']
                . " vida=" . $d['vida_efetiva_min'] . "min"
                . " updated=" . ($d['updated_at'] ?: 'null')
                . " reaberta=" . ($d['reaberto_em'] ?: 'nao')
                . " last_msg=" . ($d['last_any_msg'] ?: 'nunca'));
        }
    } else {
        logMsg("DEBUG - Nenhuma conversa aberta.");
    }
    logMsg("Nada para encerrar. FIM.");
    exit(0);
}

// Lista o que vai fechar
foreach ($convs as $i => $c) {
    logMsg("  [$i] Conv #" . $c['id']
        . " status=" . $c['status']
        . " inicio_efetivo=" . $c['inicio_efetivo']
        . " reaberta=" . ($c['reaberto_em'] ?: 'nao')
        . " last_client=" . ($c['last_client_msg'] ?: 'nunca')
        . " last_any=" . ($c['last_any_msg'] ?: 'nunca')
        . " phone=" . $c['phone']);
}

$closed = 0;
foreach ($convs as $conv) {
    try {
        $cid = intval($conv['company_id']);
        $phone = $conv['phone'];
        $name = trim(isset($conv['contact_name']) ? $conv['contact_name'] : '');
        $greeting = $name ? $name : 'cliente';

        // Mensagem padrão
        $farewell = "Ola, " . $greeting . "!\n\n"
            . "Como nao recebi retorno, vou encerrar nosso atendimento por enquanto.\n\n"
            . "Se precisar de algo, e so mandar uma nova mensagem a qualquer momento! Estamos sempre a disposicao.";

        // Tenta msg customizada
        try {
            $gSt = $pdo->prepare("SELECT inactivity_message FROM ai_guidelines WHERE company_id=? LIMIT 1");
            $gSt->execute(array($cid));
            $gRow = $gSt->fetch();
            if ($gRow && !empty(trim($gRow['inactivity_message'] ?? ''))) {
                $farewell = str_replace(
                    array('{nome}', '{protocolo}'),
                    array($greeting, isset($conv['protocol']) ? $conv['protocol'] : ''),
                    $gRow['inactivity_message']
                );
            }
        } catch (Exception $ignore) {
            // Coluna pode nao existir
        }

        // Fecha no banco
        $upd = $pdo->prepare("UPDATE conversations SET status='closed', closed_at=NOW(), closed_by='system', close_reason='inactivity' WHERE id=?");
        $upd->execute(array($conv['id']));

        // Salva msg no historico
        $inMsg = $pdo->prepare("INSERT INTO messages (company_id, conversation_id, contact_id, origin, type, content, content_text, sent_at) VALUES (?,?,?,'system','text',?,?,NOW())");
        $inMsg->execute(array($cid, $conv['id'], $conv['contact_id'], $farewell, $farewell));

        // Envia via Z-API
        $zurl = 'https://api.z-api.io/instances/' . $conv['zapi_instance'] . '/token/' . $conv['zapi_token'] . '/send-text';
        $ch = curl_init($zurl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(array('phone' => $phone, 'message' => $farewell)));
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Content-Type: application/json',
            'Client-Token: ' . (isset($conv['zapi_client_token']) ? $conv['zapi_client_token'] : '')
        ));
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $resp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err) {
            logMsg("  ERRO Z-API conv #" . $conv['id'] . ": " . $err);
        } else {
            logMsg("  OK Conv #" . $conv['id'] . " (" . $conv['protocol'] . ") encerrada. Phone=" . $phone . " HTTP=" . $httpCode);
            $closed++;
        }

        usleep(300000);

    } catch (Exception $ex) {
        logMsg("  ERRO conv #" . $conv['id'] . ": " . $ex->getMessage());
    }
}

logMsg("=== CRON FIM: " . $closed . " de " . count($convs) . " encerradas ===");
logMsg("");
