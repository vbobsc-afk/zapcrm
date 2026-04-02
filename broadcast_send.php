<?php
/**
 * broadcast_send.php
 * Processa envio de broadcast em tempo real via Server-Sent Events (SSE)
 * Chamado pelo transmissoes.html via EventSource
 */

// Carrega ambiente
foreach ([__DIR__.'/.env', dirname(__DIR__).'/.env'] as $ef) {
    if (!file_exists($ef)) continue;
    foreach (file($ef, FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $ln) {
        $ln=trim($ln); if(!$ln||$ln[0]==='#'||!str_contains($ln,'=')) continue;
        [$k,$v]=array_map('trim',explode('=',$ln,2));
        if(!isset($_ENV[$k])){$_ENV[$k]=$v;putenv("$k=$v");}
    }
    break;
}
function e(string $k, mixed $d=null): mixed { $v=$_ENV[$k]??getenv($k); return ($v!==false&&$v!==null&&$v!=='')?$v:$d; }

// Autenticação
$token = $_GET['token'] ?? '';
if (!$token) { http_response_code(401); die('token required'); }

try {
    $pdo = new PDO(
        'mysql:host='.e('DB_HOST','localhost').';dbname='.e('DB_NAME').';charset=utf8mb4',
        e('DB_USER'), e('DB_PASS'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]
    );
} catch(Throwable $ex) { http_response_code(500); die('db: '.$ex->getMessage()); }

// Verifica token — suporta Master e JWT
$uid = 0; $cid = 1;
if (str_starts_with($token, 'MASTER_')) {
    // Token master: empresa 1, uid 0
    $uid = 0; $cid = 1;
} else {
    // JWT: decodifica payload
    try {
        $parts = explode('.', $token);
        if (count($parts) === 3) {
            $pad = str_repeat('=', (4 - strlen($parts[1]) % 4) % 4);
            $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/') . $pad), true);
            if ($payload) {
                $uid = (int)($payload['id'] ?? 0);
                $cid = (int)($payload['company_id'] ?? 1);
            }
        }
    } catch(Throwable) {}
}

$bid = (int)($_GET['id'] ?? 0);
if (!$bid) { http_response_code(400); die('id required'); }

// Busca o broadcast
// Para master (cid=1) ou qualquer empresa, busca o broadcast pelo id
// Se cid=1 (master), não filtra por company para permitir acesso total
$blSql = $cid === 1
    ? "SELECT bl.*, t.zapi_instance, t.zapi_token, t.zapi_client_token FROM broadcast_lists bl JOIN terminals t ON t.id=bl.terminal_id WHERE bl.id=?"
    : "SELECT bl.*, t.zapi_instance, t.zapi_token, t.zapi_client_token FROM broadcast_lists bl JOIN terminals t ON t.id=bl.terminal_id WHERE bl.id=? AND bl.company_id=?";
$blParams = $cid === 1 ? [$bid] : [$bid, $cid];
$bl = $pdo->prepare($blSql);
$bl->execute($blParams);
$list = $bl->fetch();
if (!$list) { http_response_code(404); die('broadcast not found'); }

// Headers SSE
header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
header('X-Accel-Buffering: no'); // Nginx
header('Connection: keep-alive');
header('Access-Control-Allow-Origin: *');

// Flush helpers
function sse(string $event, array $data): void {
    echo "event: {$event}\n";
    echo "data: " . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
    if (ob_get_level()) ob_flush();
    flush();
}

// Evita timeout do PHP e mantém conexão viva
set_time_limit(0);
ini_set('max_execution_time', 0);
ini_set('default_socket_timeout', -1);
ignore_user_abort(false);

// Heartbeat: envia comentário SSE a cada N contatos para evitar timeout do proxy
$HEARTBEAT_INTERVAL = 3; // a cada 3 envios
$heartbeatCount = 0;

sse('start', ['message' => 'Iniciando envio...', 'total' => 0]);

// Marca como enviando
$pdo->prepare("UPDATE broadcast_lists SET status='sending', started_at=COALESCE(started_at,NOW()) WHERE id=?")->execute([$bid]);

// Busca contatos pendentes
$stCts = $pdo->prepare("SELECT * FROM broadcast_contacts WHERE broadcast_id=? AND status='pending' ORDER BY id ASC");
$stCts->execute([$bid]);
$contacts = $stCts->fetchAll();
$total = count($contacts);

if (!$total) {
    $pdo->prepare("UPDATE broadcast_lists SET status='sent', finished_at=NOW() WHERE id=?")->execute([$bid]);
    sse('done', ['message' => 'Nenhum contato pendente. Campanha concluída!', 'sent' => 0, 'total' => 0, 'errors' => 0]);
    exit;
}

sse('progress', ['message' => "Enviando para {$total} contato(s)...", 'sent' => 0, 'total' => $total, 'pct' => 0]);

// Configurações de envio
$interval     = max((int)($list['interval_sec'] ?? 5), 3); // mínimo 3s
$zurl         = 'https://api.z-api.io/instances/' . $list['zapi_instance'] . '/token/' . $list['zapi_token'];
$zhdrs        = ['Content-Type: application/json', 'Client-Token: ' . ($list['zapi_client_token'] ?? '')];
$msgType      = $list['message_type']    ?? 'text';
$msgContent   = $list['message_content'] ?? '';
$mediaUrl     = $list['media_url']       ?? '';
$caption      = $list['media_caption']   ?? '';
$filename     = $list['filename']        ?? '';
$useFirstName = !empty($list['use_first_name']) && (int)$list['use_first_name'] === 1;
$channel      = $list['channel']         ?? 'whatsapp'; // whatsapp | email | both
$emailSubject = $list['email_subject']   ?? '';
$emailBodyTpl = $list['email_body']      ?? '';

// Inicializa SmtpMailer se necessário
$smtp = null;
if (in_array($channel, ['email','both']) && $emailSubject) {
    $stRow = $pdo->prepare("SELECT value FROM settings WHERE company_id=? AND `key`='smtp_config'");
    $stRow->execute([$cid]);
    $smtpRow = $stRow->fetch();
    if ($smtpRow) {
        $smtpCfg = json_decode($smtpRow['value'], true) ?? [];
        if (!empty($smtpCfg['host']) && !empty($smtpCfg['from_email'])) {
            $smtp = new SmtpMailer($smtpCfg);
        }
    }
    if (!$smtp) {
        sse('progress', ['message'=>'⚠️ SMTP não configurado — e-mails serão ignorados.','sent'=>0,'total'=>$total,'pct'=>0]);
    }
}

// ─── Verifica status da instância Z-API antes de enviar ──────────────────────
if ($channel !== 'email') {
    $stCh = curl_init($zurl . '/status');
    curl_setopt_array($stCh, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>8,
        CURLOPT_HTTPHEADER=>$zhdrs, CURLOPT_SSL_VERIFYPEER=>false]);
    $stResp = curl_exec($stCh);
    $stCode = curl_getinfo($stCh, CURLINFO_HTTP_CODE);
    curl_close($stCh);
    $stData = json_decode($stResp, true) ?? [];
    $connected = ($stData['connected'] ?? false) === true;
    $stMsg = 'Instância: ' . ($stData['status'] ?? 'desconhecida')
           . ' | Conectada: ' . ($connected ? 'SIM ✅' : 'NÃO ❌')
           . ' | Número: ' . ($stData['smartphoneConnected'] ?? $stData['phone'] ?? '?');
    sse('progress', ['message' => '📡 ' . $stMsg, 'sent'=>0, 'total'=>0, 'pct'=>0]);
    if (!$connected) {
        $pdo->prepare("UPDATE broadcast_lists SET status='paused' WHERE id=?")->execute([$bid]);
        sse('done', ['message'=>'❌ Instância Z-API desconectada. Reconecte o WhatsApp e tente novamente.',
            'sent'=>0,'errors'=>0,'total'=>0,'pct'=>100]);
        exit;
    }
}
// ─────────────────────────────────────────────────────────────────────────────

// ─── Converte base64 para URL pública temporária ──────────────────────────────
$tempFileCreated = null; // caminho físico do arquivo temporário criado

function base64ToTempUrl(string $b64raw, string $filename, string $appUrl, string $uploadDir): ?string {
    // Decodifica; aceita com ou sem prefixo data:mime;base64,
    $data = $b64raw;
    if (str_contains($b64raw, ';base64,')) {
        $data = substr($b64raw, strpos($b64raw, ';base64,') + 8);
    }
    $bytes = base64_decode($data, true);
    if ($bytes === false || strlen($bytes) < 10) return null;

    // Define extensão a partir do nome ou do conteúdo
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if (!$ext) {
        // Detecta pelo magic bytes
        $magic = substr($bytes, 0, 4);
        if (str_starts_with($magic, "\xFF\xD8"))      $ext = 'jpg';
        elseif (str_starts_with($magic, "\x89PNG"))   $ext = 'png';
        elseif (str_starts_with($magic, 'GIF8'))      $ext = 'gif';
        elseif (str_starts_with($magic, 'RIFF'))      $ext = 'webp';
        elseif (str_starts_with($magic, '%PDF'))      $ext = 'pdf';
        elseif (str_starts_with($magic, 'ID3') || str_starts_with($magic, "\xFF\xFB")) $ext = 'mp3';
        elseif (str_starts_with($magic, "\x1A\x45\xDF\xA3")) $ext = 'webm';
        else $ext = 'bin';
    }

    if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
    $slug = 'bc_tmp_' . uniqid() . '_' . time() . '.' . $ext;
    $path = rtrim($uploadDir, '/') . '/' . $slug;
    if (file_put_contents($path, $bytes) === false) return null;
    return rtrim($appUrl, '/') . '/storage/uploads/' . $slug;
}

$APP_URL    = e('APP_URL', 'https://dimgrey-whale-142075.hostingersite.com');
$UPLOAD_DIR = __DIR__ . '/storage/uploads';

// Se mediaUrl for base64 (legado: campanhas criadas antes da correção), converte para arquivo
// Campanhas novas já terão URL permanente em bc_media/
if ($msgType !== 'text' && $mediaUrl && !str_starts_with($mediaUrl, 'http')) {
    $pubUrl = base64ToTempUrl($mediaUrl, $filename, $APP_URL, $UPLOAD_DIR);
    if ($pubUrl) {
        $tempFileCreated = $UPLOAD_DIR . '/' . basename($pubUrl);
        $mediaUrl = $pubUrl;

        // ── Verifica se a URL é acessível externamente (teste rápido) ────────
        $testCh = curl_init($pubUrl);
        curl_setopt_array($testCh, [
            CURLOPT_NOBODY         => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT      => 'ZapCRM-MediaCheck/1.0',
        ]);
        curl_exec($testCh);
        $testCode = curl_getinfo($testCh, CURLINFO_HTTP_CODE);
        curl_close($testCh);

        if ($testCode === 200) {
            sse('progress', ['message' => '📎 Mídia preparada e acessível: ' . $pubUrl, 'sent' => 0, 'total' => $total, 'pct' => 0]);
        } else {
            // URL não acessível — provavelmente redirecionada para HTML pelo htaccess
            sse('progress', ['message' => '⚠️ URL da mídia retornou HTTP ' . $testCode . ' — verifique storage/uploads/.htaccess', 'sent' => 0, 'total' => $total, 'pct' => 0]);
            // Tenta alternativa: pasta raiz do site
            $altDir  = __DIR__ . '/bc_media';
            $altSlug = basename($tempFileCreated);
            if (!is_dir($altDir)) mkdir($altDir, 0755, true);
            @copy($tempFileCreated, $altDir . '/' . $altSlug);
            $altUrl = rtrim($APP_URL, '/') . '/bc_media/' . $altSlug;
            // Adiciona à lista de limpeza
            $cleanupFile = $UPLOAD_DIR . '/.cleanup';
            @file_put_contents($cleanupFile, (time() + 300) . '|' . $altDir . '/' . $altSlug . "
", FILE_APPEND | LOCK_EX);
            $mediaUrl = $altUrl;
            sse('progress', ['message' => '🔄 Usando URL alternativa: ' . $altUrl, 'sent' => 0, 'total' => $total, 'pct' => 0]);
        }
        // ─────────────────────────────────────────────────────────────────────

    } else {
        sse('progress', ['message' => '⚠️ Falha ao preparar mídia — verifique o arquivo.', 'sent' => 0, 'total' => $total, 'pct' => 0]);
    }
}
// ─────────────────────────────────────────────────────────────────────────────

// ─── Classe SmtpMailer ───────────────────────────────────────────────────────
class SmtpMailer {
    private $conn = null;
    private string $host, $user, $pass, $enc, $fromEmail, $fromName;
    private int $port;

    public function __construct(array $cfg) {
        $this->host      = $cfg['host']       ?? '';
        $this->port      = (int)($cfg['port'] ?? 587);
        $this->user      = $cfg['user']       ?? '';
        $this->pass      = $cfg['pass']       ?? '';
        $this->enc       = strtolower($cfg['enc'] ?? 'tls');
        $this->fromEmail = $cfg['from_email'] ?? '';
        $this->fromName  = $cfg['from_name']  ?? '';
    }

    private function connect(): bool {
        $ctx     = stream_context_create(['ssl'=>['verify_peer'=>false,'verify_peer_name'=>false]]);
        $timeout = 15;
        if ($this->enc === 'ssl')
            $this->conn = @stream_socket_client("ssl://{$this->host}:{$this->port}",$errno,$errstr,$timeout,STREAM_CLIENT_CONNECT,$ctx);
        else
            $this->conn = @stream_socket_client("tcp://{$this->host}:{$this->port}",$errno,$errstr,$timeout);
        if (!$this->conn) return false;
        stream_set_timeout($this->conn, 15);
        $this->read();
        $this->cmd('EHLO ' . gethostname());
        if ($this->enc === 'tls') {
            $this->cmd('STARTTLS');
            stream_socket_enable_crypto($this->conn, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            $this->cmd('EHLO ' . gethostname());
        }
        if ($this->user !== '' && $this->pass !== '') {
            $this->cmd('AUTH LOGIN');
            $this->cmd(base64_encode($this->user));
            $this->cmd(base64_encode($this->pass));
        }
        return true;
    }

    private function read(): string {
        $r = '';
        while ($line = fgets($this->conn, 512)) {
            $r .= $line;
            if (strlen($line) > 3 && $line[3] === ' ') break;
        }
        return $r;
    }

    private function cmd(string $c): string {
        fwrite($this->conn, $c . "\r\n");
        return $this->read();
    }

    public function send(string $to, string $toName, string $subject, string $bodyHtml): bool {
        if (!$this->conn && !$this->connect()) return false;
        $bd  = 'bc_' . md5(uniqid());
        $frm = $this->fromName ? '"' . str_replace('"','\"',$this->fromName) . '" <' . $this->fromEmail . '>' : $this->fromEmail;
        $dst = $toName ? '"' . str_replace('"','\"',$toName) . '" <' . $to . '>' : $to;
        $enc64subj = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $plain = strip_tags(html_entity_decode(preg_replace('/<br\s*\/?>/',"\n",$bodyHtml)));
        $msg = "From: {$frm}\r\nTo: {$dst}\r\n"
             . "Subject: {$enc64subj}\r\n"
             . "MIME-Version: 1.0\r\n"
             . "Content-Type: multipart/alternative; boundary=\"{$bd}\"\r\n"
             . "Date: " . date('r') . "\r\n\r\n"
             . "--{$bd}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
             . chunk_split(base64_encode($plain)) . "\r\n"
             . "--{$bd}\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
             . chunk_split(base64_encode($bodyHtml)) . "\r\n"
             . "--{$bd}--\r\n";
        $this->cmd("MAIL FROM:<{$this->fromEmail}>");
        $this->cmd("RCPT TO:<{$to}>");
        $this->cmd('DATA');
        fwrite($this->conn, $msg . "\r\n.\r\n");
        $resp = $this->read();
        $this->cmd('RSET');
        return str_starts_with(trim($resp), '250');
    }

    public function close(): void {
        if ($this->conn) { try { $this->cmd('QUIT'); } catch(Throwable){} fclose($this->conn); $this->conn = null; }
    }
}
// ─────────────────────────────────────────────────────────────────────────────

// Função de envio Z-API
function zapiSend(string $phone, string $type, string $content, string $mediaUrl, string $caption, string $filename, string $zurl, array $zhdrs): array {
    $endpoints = [
        'text'     => ['/send-text',              ['phone'=>$phone,'message'=>$content]],
        'image'    => ['/send-image',             ['phone'=>$phone,'image'=>$mediaUrl,'caption'=>$caption]],
        'audio'    => ['/send-audio',             ['phone'=>$phone,'audio'=>$mediaUrl]],
        'video'    => ['/send-video',             ['phone'=>$phone,'video'=>$mediaUrl,'caption'=>$caption]],
        'document' => ['/send-document/pdf',      ['phone'=>$phone,'document'=>$mediaUrl,'fileName'=>$filename?:'doc.pdf']],
    ];
    [$ep, $body] = $endpoints[$type] ?? $endpoints['text'];
    $ch = curl_init($zurl.$ep);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
        CURLOPT_POSTFIELDS=>json_encode($body),CURLOPT_HTTPHEADER=>$zhdrs,
        CURLOPT_TIMEOUT=>15,CURLOPT_SSL_VERIFYPEER=>false]);
    $resp = curl_exec($ch); $code = curl_getinfo($ch,CURLINFO_HTTP_CODE); $err=curl_error($ch); curl_close($ch);
    if ($err) return ['ok'=>false,'error'=>$err,'_code'=>0];
    $r = json_decode($resp,true) ?? ['_raw'=>$resp];
    $r['_code'] = $code;
    $r['ok']    = $code >= 200 && $code < 300 && !isset($r['error']);
    return $r;
}

// Função de substituição de variáveis
function substituirVars(string $text, array $contact, bool $useFirstName=false): string {
    $nome = $contact['name'] ?? $contact['phone'] ?? '';
    // Remove prefixo de país para exibição se for só número
    if (is_numeric($nome)) $nome = 'Cliente';
    // Extrai apenas o primeiro nome se solicitado
    if ($useFirstName && $nome !== 'Cliente') {
        $partes = preg_split('/\s+/', trim($nome));
        $nome = $partes[0] ?? $nome;
        // Capitaliza primeira letra
        $nome = mb_strtoupper(mb_substr($nome,0,1)) . mb_strtolower(mb_substr($nome,1));
    }
    return str_ireplace(['{nome}','{{nome}}'], $nome, $text);
}

$sent = 0; $errors = 0;

foreach ($contacts as $idx => $c) {
    // Checa se o cliente abortou a conexão
    if (connection_aborted()) {
        $pdo->prepare("UPDATE broadcast_lists SET status='paused' WHERE id=?")->execute([$bid]);
        break;
    }

    $phone = $c['phone'];
    $nome  = $c['name'] ?? $phone;

    // Aplica substituição de variáveis
    $contentFinal = substituirVars($msgContent, $c, $useFirstName);
    $captionFinal = substituirVars($caption, $c, $useFirstName);

    try {
        $waOk    = true;
        $emailOk = true;
        $detail  = '';

        // ── WhatsApp ──────────────────────────────────────────────────────────
        if (in_array($channel, ['whatsapp','both'])) {
            $r = zapiSend($phone, $msgType, $contentFinal, $mediaUrl, $captionFinal, $filename, $zurl, $zhdrs);
            $waOk = $r['ok'] ?? false;
            if ($waOk && in_array($msgType, ['image','video']) && trim($contentFinal) !== '') {
                usleep(800000);
                zapiSend($phone, 'text', $contentFinal, '', '', '', $zurl, $zhdrs);
            }
            if ($waOk) {
                $detail .= ' [WA ✅ id:' . substr($r['messageId']??$r['zaapId']??'–',0,8) . ']';
            } else {
                $wErr   = $r['error'] ?? $r['message'] ?? ('HTTP '.$r['_code']);
                $detail .= ' [WA ❌ '.$wErr.']';
            }
        }

        // ── E-mail ────────────────────────────────────────────────────────────
        if (in_array($channel, ['email','both'])) {
            $toEmail = trim($c['email'] ?? '');
            if ($smtp && $toEmail && filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
                $subjFinal = substituirVars($emailSubject, $c, $useFirstName);
                $bodyFinal = substituirVars($emailBodyTpl, $c, $useFirstName);
                $emailOk   = $smtp->send($toEmail, $nome, $subjFinal, $bodyFinal);
                $detail   .= $emailOk ? ' [Email ✅]' : ' [Email ❌]';
            } else {
                $emailOk = ($channel === 'both'); // se canal misto, não penaliza por falta de email
                if (!$toEmail) $detail .= ' [Email ⚠️ sem endereço]';
                else           $detail .= ' [Email ❌ endereço inválido]';
            }
        }

        $ok = ($channel === 'both') ? ($waOk || $emailOk) : ($channel === 'email' ? $emailOk : $waOk);

        if ($ok) {
            $sent++;
            $msgIdVal = (isset($r) ? ($r['messageId']??$r['zaapId']??null) : null);
            $pdo->prepare("UPDATE broadcast_contacts SET status='sent', sent_at=NOW(), zapi_message_id=? WHERE id=?")
                ->execute([$msgIdVal, $c['id']]);
            $pdo->prepare("UPDATE broadcast_lists SET sent_count=sent_count+1 WHERE id=?")->execute([$bid]);
        } else {
            $errors++;
            $pdo->prepare("UPDATE broadcast_contacts SET status='error', error_msg=? WHERE id=?")
                ->execute([mb_substr(trim($detail),0,255), $c['id']]);
            $pdo->prepare("UPDATE broadcast_lists SET error_count=COALESCE(error_count,0)+1 WHERE id=?")->execute([$bid]);
        }

        $pct  = round(($idx+1) / $total * 100);
        $icon = $ok ? '✅' : '❌';
        sse('progress', [
            'message' => "{$icon} [{$pct}%] {$nome} ({$phone}){$detail}",
            'sent'    => $sent,
            'errors'  => $errors,
            'total'   => $total,
            'pct'     => $pct,
            'current' => $nome,
            'ok'      => $ok,
        ]);

    } catch(Throwable $ex) {
        $errors++;
        $pdo->prepare("UPDATE broadcast_contacts SET status='error', error_msg=? WHERE id=?")
            ->execute([mb_substr($ex->getMessage(),0,255), $c['id']]);
        sse('progress', [
            'message' => "❌ Erro em {$nome}: " . $ex->getMessage(),
            'sent'    => $sent, 'errors'=>$errors, 'total'=>$total,
            'pct'     => round(($idx+1)/$total*100), 'ok'=>false,
        ]);
    }

    // Intervalo entre envios (exceto o último)
    if ($idx < $total - 1) {
        // Heartbeat periódico: mantém conexão SSE viva durante sleeps longos
        $heartbeatCount++;
        if ($heartbeatCount >= $HEARTBEAT_INTERVAL) {
            $heartbeatCount = 0;
            // Comentário SSE — mantém proxy/nginx sem fechar a conexão
            echo ": heartbeat " . time() . "

";
            if (ob_get_level()) ob_flush();
            flush();
        }
        // Sleep em blocos de 1s para detectar abort mais rápido
        $elapsed = 0;
        while ($elapsed < $interval) {
            if (connection_aborted()) break 2;
            sleep(1);
            $elapsed++;
        }
    }
}

// Fecha conexão SMTP se aberta
if ($smtp) $smtp->close();

// Finaliza
$finalStatus = ($errors === $total && $total > 0) ? 'paused' : 'sent';
$pdo->prepare("UPDATE broadcast_lists SET status=?, finished_at=NOW() WHERE id=?")->execute([$finalStatus, $bid]);

// ─── Remove arquivo temporário de mídia após delay (Z-API é assíncrona) ─────────
// A Z-API retorna 200 imediatamente mas baixa a imagem depois — aguarda 5 min
// Também limpa possíveis arquivos em bc_media (pasta alternativa)
$altMediaCreated = str_replace('/storage/uploads/', '/bc_media/', $tempFileCreated ?? '');
if ($tempFileCreated && file_exists($tempFileCreated)) {
    // Agenda deleção: registra em arquivo de controle para limpeza posterior
    $cleanupFile = $UPLOAD_DIR . '/.cleanup';
    $entry = time() + 300 . '|' . $tempFileCreated . "
"; // 5 minutos
    @file_put_contents($cleanupFile, $entry, FILE_APPEND | LOCK_EX);
    // Tenta limpar arquivos antigos (criados há mais de 5 minutos)
    if (file_exists($cleanupFile)) {
        $lines = file($cleanupFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $remaining = [];
        foreach ($lines as $line) {
            [$expiry, $path] = explode('|', $line, 2);
            if (time() >= (int)$expiry) {
                if (file_exists($path)) @unlink($path);
            } else {
                $remaining[] = $line;
            }
        }
        @file_put_contents($cleanupFile, implode("
", $remaining) . "
");
    }
}
// ─────────────────────────────────────────────────────────────────────────────

sse('done', [
    'message' => $sent === $total
        ? "🎉 Envio concluído! {$sent} mensagens enviadas com sucesso."
        : "✅ Envio finalizado. {$sent} enviadas, {$errors} erros de {$total} total.",
    'sent'   => $sent,
    'errors' => $errors,
    'total'  => $total,
    'pct'    => 100,
]);
