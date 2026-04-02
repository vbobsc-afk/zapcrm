<?php
/**
 * ZapCRM - webhook.php  (reescrito 2026-03-29)
 *
 * REGRA DE OURO DOS PRODUTOS:
 *   Busca 100% literal. Se o cliente diz "porcelanato" e o banco
 *   não tem nenhum produto com essa palavra → lista VAZIA → IA diz
 *   que não temos e orienta a ligar para a loja. FIM.
 *   Nenhuma inferência, sinônimo ou fallback de catálogo.
 */

// ── Timezone ─────────────────────────────────────────────────
date_default_timezone_set('America/Sao_Paulo');

// ── .env ─────────────────────────────────────────────────────
foreach ([__DIR__.'/.env', dirname(__DIR__).'/.env'] as $ef) {
    if (!file_exists($ef)) continue;
    foreach (file($ef, FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $ln) {
        $ln = trim($ln);
        if (!$ln || $ln[0]==='#' || !str_contains($ln,'=')) continue;
        [$k,$v] = array_map('trim', explode('=', $ln, 2));
        if (!isset($_ENV[$k])) { $_ENV[$k]=$v; putenv("$k=$v"); }
    }
    break;
}
function e(string $k, mixed $d=null): mixed {
    $v = $_ENV[$k] ?? getenv($k);
    return ($v!==false && $v!==null && $v!=='') ? $v : $d;
}

// ── Setup ─────────────────────────────────────────────────────
header('Content-Type: application/json');
$logFile = __DIR__.'/storage/logs/webhook_debug.log';
$raw     = file_get_contents('php://input');
@file_put_contents($logFile, date('Y-m-d H:i:s').' RAW: '.substr($raw,0,400)."\n", FILE_APPEND);

$data = json_decode($raw, true);
if (!$data)                          { echo '{"ok":false}'; exit; }
if ($data['fromMe'] ?? false)        { echo '{"ok":true}';  exit; }

$ts = $data['timestamp'] ?? $data['momment'] ?? 0;
if ($ts && (time()-(int)$ts) > 300)  { echo '{"ok":true}';  exit; }

// ── Banco ─────────────────────────────────────────────────────
try {
    $pdo = new PDO(
        'mysql:host='.e('DB_HOST','localhost').';dbname='.e('DB_NAME').';charset=utf8mb4',
        e('DB_USER'), e('DB_PASS'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]
    );
    $pdo->exec("SET time_zone = '-03:00'");
} catch (Throwable $ex) { error_log('[WH] DB:'.$ex->getMessage()); echo '{"ok":false}'; exit; }

$row  = fn($s,$p=[]) => ($st=$pdo->prepare($s)) && $st->execute($p) ? ($st->fetch()?:null) : null;
$rows = fn($s,$p=[]) => ($st=$pdo->prepare($s)) && $st->execute($p) ? $st->fetchAll() : [];
$ins  = function(string $t, array $d) use($pdo): int {
    $c = implode(',', array_map(fn($x)=>"`$x`", array_keys($d)));
    $v = implode(',', array_fill(0, count($d), '?'));
    $pdo->prepare("INSERT INTO `$t` ($c) VALUES ($v)")->execute(array_values($d));
    return (int)$pdo->lastInsertId();
};

// ── Deduplicação ──────────────────────────────────────────────
$mid = $data['messageId'] ?? '';
if ($mid) {
    $ck = $pdo->prepare("SELECT id FROM messages WHERE zapi_message_id=? LIMIT 1");
    $ck->execute([$mid]);
    if ($ck->fetch()) { echo '{"ok":true}'; exit; }
}

// ── Terminal ──────────────────────────────────────────────────
$instanceId = $_GET['i'] ?? $data['instanceId'] ?? '';
$terminal   = $row("SELECT * FROM terminals WHERE zapi_instance=? AND active=1 LIMIT 1", [$instanceId]);
if (!$terminal) { echo '{"ok":false,"reason":"no_terminal"}'; exit; }
$cid = (int)$terminal['company_id'];

// ── Z-API ─────────────────────────────────────────────────────
$zurl  = 'https://api.z-api.io/instances/'.$terminal['zapi_instance'].'/token/'.$terminal['zapi_token'];
$zhdrs = ['Content-Type: application/json', 'Client-Token: '.($terminal['zapi_client_token']??'')];

$zapiText = function(string $phone, string $msg) use($zurl,$zhdrs): void {
    $ch = curl_init($zurl.'/send-text');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_POST=>true,
        CURLOPT_POSTFIELDS=>json_encode(['phone'=>$phone,'message'=>$msg]),
        CURLOPT_HTTPHEADER=>$zhdrs, CURLOPT_TIMEOUT=>15, CURLOPT_SSL_VERIFYPEER=>false]);
    curl_exec($ch); curl_close($ch);
};

try {
    // ── Telefone ──────────────────────────────────────────────
    $phone = preg_replace('/\D/', '', $data['phone'] ?? $data['from'] ?? '');
    if (!$phone || strlen($phone)<8) { echo '{"ok":true}'; exit; }

    // ── Extrai mensagem ───────────────────────────────────────
    $type='text'; $txt=''; $murl=null; $imgB64=null; $imgMime='image/jpeg';

    if (!empty($data['text']['message'])) {
        $txt = $data['text']['message'];

    } elseif (!empty($data['image'])) {
        $type = 'image';
        $murl = $data['image']['imageUrl'] ?? null;
        $txt  = $data['image']['caption'] ?? '';
        if ($murl && ($ak=e('CLAUDE_API_KEY',''))) {
            try {
                $imgData = @file_get_contents($murl);
                if ($imgData && strlen($imgData)>100) {
                    $imgB64 = base64_encode($imgData);
                    if (str_contains($murl,'.png'))  $imgMime='image/png';
                    elseif (str_contains($murl,'.gif'))  $imgMime='image/gif';
                    elseif (str_contains($murl,'.webp')) $imgMime='image/webp';
                    $ch = curl_init('https://api.anthropic.com/v1/messages');
                    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
                        CURLOPT_POSTFIELDS=>json_encode(['model'=>e('CLAUDE_MODEL','claude-sonnet-4-20250514'),
                            'max_tokens'=>200,'messages'=>[['role'=>'user','content'=>[
                                ['type'=>'image','source'=>['type'=>'base64','media_type'=>$imgMime,'data'=>$imgB64]],
                                ['type'=>'text','text'=>'Descreva esta imagem em 1-2 frases em português.'],
                            ]]]]),
                        CURLOPT_HTTPHEADER=>['Content-Type: application/json','x-api-key: '.$ak,'anthropic-version: 2023-06-01'],
                        CURLOPT_TIMEOUT=>20]);
                    $r=json_decode(curl_exec($ch),true); curl_close($ch);
                    $desc=$r['content'][0]['text']??'';
                    $txt = $txt ? "$txt | $desc" : $desc;
                }
            } catch(Throwable $e){ error_log('[WH] img:'.$e->getMessage()); }
        }
        if (!$txt) $txt='[imagem recebida]';

    } elseif (!empty($data['audio'])) {
        $type='audio'; $murl=$data['audio']['audioUrl']??null; $txt='[áudio]';

    } elseif (!empty($data['video'])) {
        $type='video'; $murl=$data['video']['videoUrl']??null; $txt=$data['video']['caption']??'[vídeo]';

    } elseif (!empty($data['document'])) {
        $type='document'; $murl=$data['document']['documentUrl']??null; $txt=$data['document']['fileName']??'[doc]';

    } else {
        $txt='[mensagem não suportada]';
    }

    // ── Contato (busca pelo número normalizado, pega o mais recente) ──
    $phoneNorm = strlen($phone) > 11 && str_starts_with($phone, '55') ? substr($phone, 2) : $phone;
    $contact = $row("SELECT * FROM contacts WHERE company_id=? AND REPLACE(REPLACE(REPLACE(phone,'+',''),'-',''),' ','') LIKE ? ORDER BY id DESC LIMIT 1",
        [$cid, '%'.$phoneNorm]);
    if (!$contact) {
        $cntId   = $ins('contacts',['company_id'=>$cid,'phone'=>$phone,
            'name'=>$data['senderName']??$phone,'terminal_id'=>$terminal['id'],
            'source'=>'whatsapp','mode'=>'ai','total_messages'=>0]);
        $contact = $row("SELECT * FROM contacts WHERE id=?",[$cntId]);
    }

    // ── Conversa (busca mais recente, independente do status) ──
    $conv = $row("SELECT c.* FROM conversations c
        JOIN contacts ct ON ct.id = c.contact_id
        WHERE c.company_id=?
          AND REPLACE(REPLACE(REPLACE(ct.phone,'+',''),'-',''),' ','') LIKE ?
        ORDER BY c.id DESC LIMIT 1",
        [$cid, '%'.$phoneNorm]);

    if (!$conv) {
        // Nunca conversou — criar nova conversa
        $proto  = 'P'.date('ymd').str_pad($contact['id'],6,'0',STR_PAD_LEFT);
        $convId = $ins('conversations',['company_id'=>$cid,'contact_id'=>$contact['id'],
            'terminal_id'=>$terminal['id'],'protocol'=>$proto,'status'=>'open','mode'=>'ai','mode_changed_at'=>date('Y-m-d H:i:s')]);
        $conv   = $row("SELECT * FROM conversations WHERE id=?",[$convId]);

    } elseif ($conv['status'] === 'closed') {
        // Cliente respondeu conversa encerrada — reabrir silenciosamente
        $pdo->prepare("UPDATE conversations SET status='open', mode='ai', mode_changed_at=NOW(), reaberto_em=NOW(), motivo_reabertura='cliente_respondeu', updated_at=NOW(), closed_at=NULL, closed_by=NULL, close_reason=NULL WHERE id=?")
            ->execute([$conv['id']]);

        // Inserir separador visual no chat
        $ins('messages', [
            'company_id'      => $cid,
            'conversation_id' => $conv['id'],
            'contact_id'      => $contact['id'],
            'origin'          => 'system',
            'type'            => 'text',
            'content'         => '🔄 Nova mensagem — conversa reaberta',
            'content_text'    => '🔄 Nova mensagem — conversa reaberta'
        ]);

        // Atualizar objeto local
        $conv['status'] = 'open';
        $conv['mode']   = 'ai';
    }

    // ── Salva mensagem ────────────────────────────────────────
    $msgId = $ins('messages',['company_id'=>$cid,'conversation_id'=>$conv['id'],'contact_id'=>$contact['id'],
        'zapi_message_id'=>$mid?:null,'origin'=>'contact',
        'type'=>$type,'content'=>$txt,'content_text'=>$txt,'media_url'=>$murl]);
    $pdo->prepare("UPDATE contacts SET last_message=?,last_message_at=NOW(),total_messages=COALESCE(total_messages,0)+1 WHERE id=?")
        ->execute([mb_substr($txt,0,500),$contact['id']]);
    $pdo->prepare("UPDATE conversations SET updated_at=NOW() WHERE id=?")->execute([$conv['id']]);

    // ── Detecção de intenção via Claude ───────────────────────
    $intentData = null;
    if ($txt && strlen($txt) > 3) {
        try {
            $ak = e('CLAUDE_API_KEY','');
            if ($ak) {
                $intentPrompt = 'Analise esta mensagem de cliente e retorne APENAS JSON valido (sem markdown):
{"intent":"purchase|complaint|support|info|cancel|angry|neutral|other","sentiment":"positive|negative|neutral","score":-1.0 a 1.0,"transfer":true ou false,"summary":"frase curta"}
purchase=quer comprar/orçamento. complaint=reclamação. support=precisa de ajuda técnica. info=pedindo informação. cancel=quer cancelar. angry=irritado/bravo. neutral=neutro/saudação. other=outros.
transfer=true se o cliente estiver muito bravo ou pedindo para falar com humano.
Mensagem: "'.addslashes(mb_substr($txt,0,500)).'"';
                $chI = curl_init('https://api.anthropic.com/v1/messages');
                curl_setopt_array($chI,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
                    CURLOPT_POSTFIELDS=>json_encode([
                        'model'=>'claude-haiku-4-5-20251001','max_tokens'=>150,'temperature'=>0.1,
                        'messages'=>[['role'=>'user','content'=>$intentPrompt]]
                    ]),
                    CURLOPT_HTTPHEADER=>['Content-Type: application/json','x-api-key: '.$ak,'anthropic-version: 2023-06-01'],
                    CURLOPT_TIMEOUT=>15,CURLOPT_CONNECTTIMEOUT=>5]);
                $iResp = curl_exec($chI);
                curl_close($chI);
                $iDec = json_decode($iResp,true);
                $iTxt = trim($iDec['content'][0]['text']??'');
                if ($iTxt && ($iJson = json_decode($iTxt,true))) {
                    $intentData = $iJson;
                } elseif ($iTxt && preg_match('/\{.*\}/s',$iTxt,$im)) {
                    $intentData = json_decode($im[0],true);
                }
            }
        } catch(Throwable $eI) {
            @file_put_contents($logFile??'/tmp/wh_intent.log', date('Y-m-d H:i:s')." INTENT ERR: ".$eI->getMessage()."\n", FILE_APPEND);
        }
    }
    if ($intentData) {
        try {
            $pdo->prepare("UPDATE messages SET intent=?, intent_score=? WHERE id=?")
                ->execute([$intentData['intent']??'neutral', (float)($intentData['score']??0), $msgId]);
            // Atualiza intent da conversa sempre
            $detectedIntent = $intentData['intent'] ?? 'neutral';
            $pdo->prepare("UPDATE conversations SET intent=? WHERE id=?")->execute([$detectedIntent, $conv['id']]);
            // Auto-transferir para humano se necessario
            $shouldTransfer = !empty($intentData['transfer']);
            // Verificar lista de intencoes que auto-transferem
            if (!$shouldTransfer && !empty($guide['transferir_intencoes'])) {
                $tiList = json_decode($guide['transferir_intencoes'], true) ?: [];
                if (in_array($detectedIntent, $tiList)) {
                    $shouldTransfer = true;
                }
            }
            if ($shouldTransfer && ($conv['mode']??'ai')==='ai') {
                $pdo->prepare("UPDATE conversations SET mode='human',status='waiting' WHERE id=?")->execute([$conv['id']]);
                $conv['mode'] = 'human'; // Sincroniza objeto local
                $zapiText($phone, "👤 Transferindo para um atendente. Aguarde um momento!");
                @file_put_contents($logFile??'/tmp/wh_intent.log', date('Y-m-d H:i:s')." AUTO-TRANSFER conv=".$conv['id']." intent=".$detectedIntent."\n", FILE_APPEND);
            }
        } catch(Throwable $eU) {}
    }

    // ── Modo humano ───────────────────────────────────────────
    if (($conv['mode']??'ai')==='human') {
        if ($conv['assigned_to'])
            $ins('notifications',['company_id'=>$cid,'user_id'=>$conv['assigned_to'],
                'type'=>'new_message','title'=>'💬 Nova msg de '.($contact['name']??$phone),
                'link'=>'/atendimento?conv='.$conv['id']]);
        echo '{"ok":true}'; exit;
    }

    // ── Transcrição de áudio ──────────────────────────────────
    if ($type==='audio' && $murl) {
        $ak2 = e('CLAUDE_API_KEY','');
        if ($ak2) {
            try {
                $audioData = @file_get_contents($murl);
                if ($audioData && strlen($audioData)>100) {
                    $mime='audio/ogg';
                    if (str_contains($murl,'.mp3'))  $mime='audio/mpeg';
                    elseif (str_contains($murl,'.mp4')||str_contains($murl,'.m4a')) $mime='audio/mp4';
                    elseif (str_contains($murl,'.webm')) $mime='audio/webm';
                    elseif (str_contains($murl,'.wav'))  $mime='audio/wav';
                    $chT = curl_init('https://api.anthropic.com/v1/messages');
                    curl_setopt_array($chT,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
                        CURLOPT_POSTFIELDS=>json_encode(['model'=>e('CLAUDE_MODEL','claude-sonnet-4-20250514'),
                            'max_tokens'=>500,'messages'=>[['role'=>'user','content'=>[
                                ['type'=>'text','text'=>'Transcreva este áudio em português. Retorne somente a transcrição.'],
                            ]]]]),
                        CURLOPT_HTTPHEADER=>['Content-Type: application/json','x-api-key: '.$ak2,'anthropic-version: 2023-06-01'],
                        CURLOPT_TIMEOUT=>25]);
                    $rT=json_decode(curl_exec($chT),true); curl_close($chT);
                    $tr=trim($rT['content'][0]['text']??'');
                    if ($tr) {
                        $txt = $tr;
                        $pdo->prepare("UPDATE messages SET content_text=?,content=? WHERE conversation_id=? AND origin='contact' ORDER BY id DESC LIMIT 1")
                            ->execute([$txt,$txt,$conv['id']]);
                    }
                }
            } catch(Throwable $eAu){ error_log('[WH] audio:'.$eAu->getMessage()); }
        }
        if (!$txt || $txt==='[áudio]') $txt='[Áudio recebido — não foi possível transcrever]';
    }

    // ── Diretrizes ────────────────────────────────────────────
    $guide  = $row("SELECT * FROM ai_guidelines WHERE company_id=?",[$cid]);
    $apiKey = e('CLAUDE_API_KEY','');
    if (!$guide || !trim($guide['system_prompt']??'') || !$apiKey) { echo '{"ok":true}'; exit; }

    // ── Verificar se IA deve responder ───────────────────────
    $iaDeveResponder = true;

    // 1. Flag principal: IA assume automaticamente?
    if (isset($guide['ia_assume_automatico']) && !$guide['ia_assume_automatico']) {
        $iaDeveResponder = false;
        @file_put_contents($logFile, date('Y-m-d H:i:s')." IA BLOQUEADA: ia_assume_automatico=0 conv={$conv['id']}\n", FILE_APPEND);
    }

    // 2. Conversa em modo humano = IA nao interfere
    if ($conv['mode'] === 'human' || $conv['mode'] === 'in_progress') {
        $iaDeveResponder = false;
        @file_put_contents($logFile, date('Y-m-d H:i:s')." IA BLOQUEADA: mode={$conv['mode']} conv={$conv['id']}\n", FILE_APPEND);
    }

    // 3. Verificar horario comercial (se ia_fora_horario=0, IA nao responde fora do horario)
    if ($iaDeveResponder && isset($guide['ia_fora_horario']) && !$guide['ia_fora_horario']) {
        $horarios = json_decode($guide['office_hours'] ?? '{}', true) ?: [];
        $diasMap  = ['Mon'=>'seg','Tue'=>'ter','Wed'=>'qua','Thu'=>'qui','Fri'=>'sex','Sat'=>'sab','Sun'=>'dom'];
        $diaKey   = $diasMap[date('D')] ?? 'seg';
        $h        = $horarios[$diaKey] ?? ['ativo'=>false,'abre'=>'08:00','fecha'=>'18:00'];
        $horaAtual = date('H:i');

        if (!($h['ativo'] ?? false)) {
            // Dia inativo
            $iaDeveResponder = false;
            @file_put_contents($logFile, date('Y-m-d H:i:s')." IA BLOQUEADA: dia $diaKey inativo conv={$conv['id']}\n", FILE_APPEND);
        } elseif ($horaAtual < ($h['abre'] ?? '08:00') || $horaAtual >= ($h['fecha'] ?? '18:00')) {
            // Fora do horario
            $iaDeveResponder = false;
            @file_put_contents($logFile, date('Y-m-d H:i:s')." IA BLOQUEADA: fora horario ($horaAtual) conv={$conv['id']}\n", FILE_APPEND);
        }

        // Enviar mensagem de fora do horario se configurada
        if (!$iaDeveResponder && !empty(trim($guide['msg_fora_horario'] ?? ''))) {
            $zapiText($phone, trim($guide['msg_fora_horario']));
            @file_put_contents($logFile, date('Y-m-d H:i:s')." MSG FORA HORARIO enviada conv={$conv['id']}\n", FILE_APPEND);
        }
    }

    // 4. Max mensagens da IA atingido? (conta só msgs REAIS da IA, excluindo "verificando...")
    if ($iaDeveResponder && ($guide['ia_max_mensagens'] ?? 0) > 0) {
        $modeRef = $conv['mode_changed_at'] ?? $conv['created_at'] ?? '2000-01-01';
        $aiMsgCount = (int)($row("SELECT COUNT(*) as c FROM messages WHERE conversation_id=? AND origin='ai' AND created_at >= ? AND content_text NOT LIKE '%verificando%'", [$conv['id'], $modeRef])['c'] ?? 0);
        if ($aiMsgCount >= (int)$guide['ia_max_mensagens']) {
            $iaDeveResponder = false;
            // Auto-transferir para humano
            $pdo->prepare("UPDATE conversations SET mode='human',status='waiting' WHERE id=?")->execute([$conv['id']]);
            $zapiText($phone, "👤 Transferindo para um atendente humano. Aguarde um momento!");
            @file_put_contents($logFile, date('Y-m-d H:i:s')." IA BLOQUEADA: max_msgs=$aiMsgCount conv={$conv['id']}\n", FILE_APPEND);
            echo '{"ok":true}'; exit;
        }
    }

    // Se IA nao deve responder, apenas salvar msg e sair
    if (!$iaDeveResponder) {
        echo '{"ok":true}'; exit;
    }

    // ── Transferência para humano — VERIFICAÇÃO PRIORITÁRIA ───
    // Lista de palavras que SEMPRE transferem, independente das configurações do banco
    $kwsFixas   = ['atendente','humano','gerente','pessoa real','falar com alguem',
                   'falar com alguém','quero humano','quero atendente'];
    $kwsBanco   = array_map('trim', explode(',', $guide['transfer_keywords']??''));
    $kwsTodas   = array_unique(array_merge($kwsFixas, array_filter($kwsBanco)));

    foreach ($kwsTodas as $kw) {
        if ($kw && mb_stripos($txt, $kw) !== false) {
            // Muda para humano
            $pdo->prepare("UPDATE conversations SET mode='human',status='waiting' WHERE id=?")->execute([$conv['id']]);
            // Avisa o cliente
            $zapiText($phone, "👤 Transferindo você para um de nossos atendentes. Por favor, aguarde um momento!");
            // Notifica agente se houver
            if ($conv['assigned_to']) {
                $ins('notifications',['company_id'=>$cid,'user_id'=>$conv['assigned_to'],
                    'type'=>'transfer','title'=>'🔔 '.($contact['name']??$phone).' pediu atendimento humano',
                    'link'=>'/atendimento?conv='.$conv['id']]);
            }
            @file_put_contents($logFile, date('Y-m-d H:i:s')." TRANSFER: keyword='$kw' conv={$conv['id']}\n", FILE_APPEND);
            echo '{"ok":true}'; exit;
        }
    }

    // ════════════════════════════════════════════════════════
    // BUSCA DE PRODUTOS — ESTRITAMENTE LITERAL
    //
    // Extraímos as palavras que o cliente digitou (sem stopwords).
    // Buscamos EXATAMENTE essas palavras no banco (LIKE '%palavra%').
    // Se não achar NADA → $listaProd vazio → IA informa que não temos.
    // NÃO há sinônimos, expansão de termos ou fallback de catálogo.
    // ════════════════════════════════════════════════════════

    $stopW = [
        'tem','nao','não','sim','ola','olá','bom','boa','dia','que','como',
        'para','por','você','voce','qual','quais','quero','preciso','pode',
        'favor','quanto','custa','valor','vcs','temos','meu','minha','tinha',
        'sobre','queria','gostaria','tenho','seria','mas','ter','algum','alguma',
        'tipo','tipos','ver','lista','mostrar','coisa','coisas','produto','produtos',
        'item','items','itens','vende','vendem','vender','disponivel','disponível',
        'estoque','catalogo','catálogo','oi','tarde','noite','manhã','manha',
        'vocês','voces','suas','seus','isso','esse','esta','este','aquele','aquela',
        'mais','menos','muito','pouco','aqui','loja','tudo','nada','bem','mal',
        'ótimo','otimo','uns','umas','seu','sua','diz','diga','fale','info',
        'ajuda','ajudar','informação','informaçao','dúvida','duvida','ola',
    ];

    $txtNorm  = mb_strtolower(preg_replace('/[^\w\s]/u','',$txt),'UTF-8');
    $palavras = array_values(array_unique(array_filter(
        preg_split('/\s+/u', $txtNorm),
        fn($w) => mb_strlen($w,'UTF-8') >= 3 && !in_array($w, $stopW)
    )));

    $listaProd       = [];
    $termoBuscado    = implode(' ', $palavras);
    $totalEncontrado = 0;

    if (!empty($palavras)) {
        // Cada palavra buscada literalmente em name, sku, category e brand
        $partes = [];
        $params = [$cid];
        foreach ($palavras as $w) {
            $partes[] = "(LOWER(name) LIKE ? OR LOWER(sku) LIKE ? OR LOWER(category) LIKE ? OR LOWER(brand) LIKE ?)";
            $params[]  = "%{$w}%";
            $params[]  = "%{$w}%";
            $params[]  = "%{$w}%";
            $params[]  = "%{$w}%";
        }
        $where = implode(' OR ', $partes);

        $st = $pdo->prepare(
            "SELECT name, sku, category, brand, price, stock, unit
             FROM products
             WHERE company_id=? AND deleted_at IS NULL AND active=1 AND ($where)
             ORDER BY (stock>0) DESC, category ASC, price ASC"
        );
        $st->execute($params);
        $todos           = $st->fetchAll();
        $totalEncontrado = count($todos);

        // DISTINCT por nome + máximo 3 por categoria + 15 total
        $catCont  = [];
        $nomesOk  = [];
        foreach ($todos as $p) {
            if (count($listaProd) >= 15)           break;  // máx 15 total
            $cat  = trim($p['category']??'')?:'Geral';
            $nome = mb_strtolower(trim($p['name']??''),'UTF-8');
            if (isset($nomesOk[$nome]))            continue;
            if (($catCont[$cat]??0) >= 3)          continue;  // máx 3 por cat
            $nomesOk[$nome] = true;
            $catCont[$cat]  = ($catCont[$cat]??0)+1;
            $listaProd[]    = $p;
        }
        @file_put_contents($logFile, date('Y-m-d H:i:s')
            ." BUSCA: [".implode(',',$palavras)."] encontrados=$totalEncontrado exibindo=".count($listaProd)."\n", FILE_APPEND);
    }

    // ── Pedidos ───────────────────────────────────────────────
    $stPed = $pdo->prepare(
        "SELECT order_number,status,tracking_code,carrier,estimated_delivery,notes,total_amount
         FROM orders WHERE company_id=? AND customer_phone=? AND deleted_at IS NULL
         ORDER BY created_at DESC LIMIT 5"
    );
    $stPed->execute([$cid,$phone]);
    $listaPed = $stPed->fetchAll();

    // ── Histórico ─────────────────────────────────────────────
    $hist = array_reverse($rows(
        "SELECT origin,content_text,content,type FROM messages WHERE conversation_id=? ORDER BY id DESC LIMIT 16",
        [$conv['id']]
    ));

    // ════════════════════════════════════════════════════════
    // SYSTEM PROMPT
    // As diretrizes são lidas do banco A CADA mensagem recebida.
    // O guide foi buscado na linha ~209: $guide = $row("SELECT * FROM ai_guidelines...")
    // ════════════════════════════════════════════════════════
    $cname  = trim($contact['name']??'');

    // Loga as diretrizes para debug (primeiros 150 chars)
    $_guidePreview = mb_substr(trim($guide['system_prompt']??'[VAZIO]'), 0, 150);
    @file_put_contents($logFile, date('Y-m-d H:i:s')." DIRETRIZES: len=".strlen($guide['system_prompt']??'')." preview=$_guidePreview\n", FILE_APPEND);

    $system  = trim($guide['system_prompt']);

    // Proteção: se system_prompt estiver vazio, usa fallback básico
    if (!$system) {
        $system = "Você é um assistente de atendimento ao cliente. Seja educado e prestativo.";
        @file_put_contents($logFile, date('Y-m-d H:i:s')." DIRETRIZES: VAZIO — usando fallback!\n", FILE_APPEND);
    }

    $system .= "\n\nTOM: ".($guide['voice_tone']??'semiformal');
    if ($cname && $cname!==$phone) $system .= "\nCLIENTE: $cname";
    $system .= "\n\n";

    // Regra dos produtos — pequena, direta, inviolável
    $system .= "=== REGRA DOS PRODUTOS ===\n";
    $system .= "Você SOMENTE pode falar dos produtos listados abaixo.\n";
    $system .= "Se não estiver na lista = NÃO TEMOS. Oriente o cliente a contatar a loja.\n";
    $system .= "PROIBIDO inventar ou usar conhecimento externo sobre produtos.\n";
    $system .= "=========================\n\n";

    // Bloco de produtos
    if (!empty($listaProd)) {
        $cats   = [];
        foreach ($listaProd as $p) {
            $cat = trim($p['category']??'')?:'Geral';
            $cats[$cat][] = $p;
        }
        $nI      = count($listaProd);
        $temMais = $totalEncontrado > $nI;

        $system .= "PRODUTOS para \"$termoBuscado\" ($nI resultado".($nI===1?'':'s').")";
        if ($temMais) $system .= " — 5 por categoria, há mais disponíveis";
        $system .= ":\n\n";

        foreach ($cats as $cat => $prods) {
            $system .= "[$cat]\n";
            foreach ($prods as $p) {
                $sq = (int)($p['stock']??0);
                $system .= ($sq>0?'✅':'❌').' '.($p['name']??'');
                if ($p['price']) $system .= ' | R$ '.number_format((float)$p['price'],2,',','.');
                $system .= ' | Estoque: '.$sq.($p['unit']?' '.$p['unit']:'')."\n";
            }
            $system .= "\n";
        }
        $system .= "FIM DA LISTA — produto fora desta lista = não temos.\n\n";

    } else {
        if ($termoBuscado) {
            $system .= "BUSCA POR \"$termoBuscado\": NENHUM PRODUTO ENCONTRADO NO BANCO.\n";
            $system .= "INSTRUÇÃO: Diga ao cliente que não encontramos \"$termoBuscado\" em nosso catálogo ";
            $system .= "e que ele deve entrar em contato com a loja para verificar disponibilidade.\n";
            $system .= "NÃO cite nenhum produto. NÃO sugira alternativas.\n\n";
        } else {
            $system .= "O cliente não especificou produto. Pergunte o que ele está procurando.\n\n";
        }
    }

    // Pedidos
    if (!empty($listaPed)) {
        $stMap = ['pending'=>'⏳ Pendente','confirmed'=>'✅ Confirmado','processing'=>'🔧 Em produção',
                  'shipped'=>'📦 Enviado','out_for_delivery'=>'🚚 Saiu p/ entrega',
                  'delivered'=>'✅ Entregue','returned'=>'↩️ Devolvido','cancelled'=>'❌ Cancelado'];
        $system .= "PEDIDOS DO CLIENTE:\n";
        foreach ($listaPed as $p) {
            $system .= '• #'.($p['order_number']??'?').' | '.($stMap[$p['status']??'']??$p['status']??'?');
            if ($p['tracking_code'])     $system .= ' | Rastreio: '.$p['tracking_code'];
            if ($p['carrier'])           $system .= ' | '.$p['carrier'];
            if ($p['estimated_delivery']) $system .= ' | Prev: '.$p['estimated_delivery'];
            $system .= "\n";
        }
        $system .= "\n";
    }

    // PIX e pedido JSON
    $pixKey='';
    if (preg_match('/pix[:\s]+([^\s\n,;]+)/i',$guide['system_prompt']??'',$px)) $pixKey=trim($px[1]);
    elseif (preg_match('/cnpj[:\s]*([\d.\/-]+)/i',$guide['system_prompt']??'',$px)) $pixKey=trim($px[1]);
    $system .= "PEDIDO: Quando confirmar compra, inclua ao final:\n";
    $system .= '##PEDIDO##{"nome":"<nome>","end":"<end>","obs":"<obs>","itens":[{"n":"<prod>","q":<qtd>,"p":<preco>}]}##FIM##'."\n";
    if ($pixKey) $system .= "PIX: $pixKey\n";

    // ── Histórico de mensagens ────────────────────────────────
    // Inclui mensagens do cliente E respostas reais da IA para manter contexto.
    // Mensagens automáticas ("verificando...", "reaberta") são excluídas.
    // Isso permite que a IA saiba qual lista de produtos enviou e qual
    // produto o cliente escolheu ao digitar um número.
    $msgs = [];
    foreach ($hist as $m) {
        $content = trim($m['content_text']??'');
        if (!$content && is_string($m['content'])) $content=trim($m['content']);
        if (!$content || $content===$txt) continue;
        // Pular mensagens automáticas do sistema
        if (mb_stripos($content, 'verificando') !== false) continue;
        if (mb_stripos($content, 'conversa reaberta') !== false) continue;
        if ($m['type']==='audio') $content='[áudio]';
        $role = ($m['origin'] === 'contact') ? 'user' : 'assistant';
        // Evitar dois user ou dois assistant seguidos (Claude exige alternância)
        if (!empty($msgs) && $msgs[count($msgs)-1]['role'] === $role) {
            // Se duplicado, concatena ao anterior
            $msgs[count($msgs)-1]['content'] .= "\n" . $content;
        } else {
            $msgs[] = ['role'=>$role, 'content'=>$content];
        }
    }
    if ($type==='image' && !empty($imgB64)) {
        $msgs[] = ['role'=>'user','content'=>[
            ['type'=>'image','source'=>['type'=>'base64','media_type'=>$imgMime,'data'=>$imgB64]],
            ['type'=>'text','text'=>$txt?:'O que há nesta imagem?'],
        ]];
    } else {
        $msgs[] = ['role'=>'user','content'=>$txt];
    }
    if (count($msgs)>20) $msgs = array_slice($msgs,-20);
    // Garantir que começa com 'user' (exigência do Claude)
    while (!empty($msgs) && $msgs[0]['role'] !== 'user') {
        array_shift($msgs);
    }
    if (empty($msgs)) $msgs = [['role'=>'user','content'=>$txt]];

    // ── AVISO "VERIFICANDO..." ────────────────────────────────
    // Envia mensagem real antes da IA responder (mais confiável que "digitando")
    // Só envia se for a primeira mensagem ou se passou mais de 5 min desde o aviso
    $_lastAvisoKey = 'aviso_'.$conv['id'];
    $_lastAviso = $row("SELECT content_text, created_at FROM messages WHERE conversation_id=? AND origin='ai' AND content_text LIKE '%verificando%' ORDER BY id DESC LIMIT 1", [$conv['id']]);
    $_deveEnviarAviso = true;
    if ($_lastAviso) {
        $_secsAtras = time() - strtotime($_lastAviso['created_at']);
        if ($_secsAtras < 300) $_deveEnviarAviso = false; // não repete em menos de 5 min
    }
    if ($_deveEnviarAviso) {
        $_avisoTxt = "⏳ Aguarde um momento, estou verificando as informações para você...";
        $zapiText($phone, $_avisoTxt);
        // Salva no banco para o controle de repetição funcionar
        $ins('messages',['company_id'=>$cid,'conversation_id'=>$conv['id'],'contact_id'=>$contact['id'],
            'origin'=>'ai','type'=>'text','content'=>$_avisoTxt,'content_text'=>$_avisoTxt,'sent_at'=>date('Y-m-d H:i:s')]);
    }


    // ── Claude ────────────────────────────────────────────────
    @file_put_contents($logFile, date('Y-m-d H:i:s')
        ." CLAUDE CALL: sys=".strlen($system)." produtos=".count($listaProd)." msgs=".count($msgs)."\n", FILE_APPEND);

    $reply=''; $claudeErr='';
    for ($att=1; $att<=2; $att++) {
        $ch = curl_init('https://api.anthropic.com/v1/messages');
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
            CURLOPT_POSTFIELDS=>json_encode([
                'model'       => ($guide['claude_model']??'')?:e('CLAUDE_MODEL','claude-sonnet-4-20250514'),
                'max_tokens'  => (int)($guide['max_tokens']??600),
                'temperature' => 0.0,
                'system'      => $system,
                'messages'    => $msgs,
            ]),
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','x-api-key: '.$apiKey,'anthropic-version: 2023-06-01'],
            CURLOPT_TIMEOUT=>55, CURLOPT_CONNECTTIMEOUT=>10]);
        $resp    = curl_exec($ch);
        $curlErr = curl_error($ch);
        $hCode   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        @file_put_contents($logFile, date('Y-m-d H:i:s')." CLAUDE RESP att=$att http=$hCode err='$curlErr' body=".substr($resp??'',0,200)."\n", FILE_APPEND);

        if ($curlErr)                        { $claudeErr=$curlErr; if($att<2){sleep(2);continue;} break; }
        $dec = json_decode($resp,true);
        if (!$dec)                           { $claudeErr='decode fail'; if($att<2){sleep(2);continue;} break; }
        if (isset($dec['error'])) {
            $claudeErr = $dec['error']['message']??'api err';
            if (($dec['error']['type']??'')==='overloaded_error' && $att<2) { sleep(3); continue; }
            break;
        }
        $reply = trim($dec['content'][0]['text']??'');
        if ($reply) break;
        $claudeErr='resposta vazia';
    }

    if (!$reply) {
        @file_put_contents($logFile, date('Y-m-d H:i:s')." FALLBACK: $claudeErr\n", FILE_APPEND);
        error_log("[WEBHOOK ERROR] Claude sem resposta | erro: $claudeErr | numero: $phone | " . date('Y-m-d H:i:s'));
        http_response_code(200);
        echo '{"ok":false,"reason":"claude_unavailable"}';
        exit;
    }

    // ── Pedido JSON ───────────────────────────────────────────
    $replyFinal=$reply; $orderHtml=null; $orderNum=null; $orderTotal=0;
    if (preg_match('/##PEDIDO##(.*?)##FIM##/s',$reply,$pm)) {
        $replyFinal = trim(str_replace($pm[0],'',$reply));
        $json = json_decode(trim($pm[1]),true);
        if ($json) {
            $nCli=trim($json['nome']??($contact['name']??$phone));
            $end =trim($json['end']??'');
            $obs =trim($json['obs']??'');
            $itens=[]; $total=0;
            foreach(($json['itens']??[]) as $it){
                $n=trim($it['n']??''); $q=(int)($it['q']??0); $pr=(float)($it['p']??0);
                if($n&&$q>0){$itens[]=['n'=>$n,'q'=>$q,'p'=>$pr,'s'=>$q*$pr];$total+=$q*$pr;}
            }
            // Gerar número legível PED-YYYYMMDD-XXX
            $today = date('Ymd');
            $prefix = "PED-{$today}-";
            $lastNum = $row("SELECT order_number FROM orders WHERE company_id=? AND order_number LIKE ? ORDER BY id DESC LIMIT 1",[$cid,$prefix.'%']);
            $seq = 1;
            if ($lastNum && preg_match('/-(\d+)$/', $lastNum['order_number'] ?? '', $m2)) $seq = (int)$m2[1] + 1;
            $proto = $prefix . str_pad($seq, 3, '0', STR_PAD_LEFT);
            // Calcular entrega prevista (+2 dias úteis)
            $dtEnt = new DateTime();
            $addedDays = 0;
            while ($addedDays < 2) { $dtEnt->modify('+1 day'); if ((int)$dtEnt->format('N') < 6) $addedDays++; }
            $estDelivery = $dtEnt->format('Y-m-d');
            try{
                $orderId = $ins('orders',['company_id'=>$cid,'contact_id'=>$contact['id'],'order_number'=>$proto,
                    'customer_name'=>$nCli,'customer_phone'=>$phone,'shipping_address'=>$end,
                    'notes'=>$obs,'total_amount'=>$total,'status'=>'pending','source'=>'api',
                    'order_date'=>date('Y-m-d'),'estimated_delivery'=>$estDelivery,'freight_amount'=>0,
                    'items_json'=>json_encode($itens,JSON_UNESCAPED_UNICODE)]);
                // Salvar itens na tabela order_items
                foreach($itens as $it){
                    $ins('order_items',['order_id'=>$orderId,'description'=>$it['n'],
                        'quantity'=>$it['q'],'unit_price'=>$it['p'],'subtotal'=>$it['s']]);
                }
            }catch(Throwable $eOrd){error_log('[WH] pedido:'.$eOrd->getMessage());}
            $cnome=$row("SELECT name FROM companies WHERE id=? LIMIT 1",[$cid])['name']??'Loja';
            $rows2='';
            foreach($itens as $it)
                $rows2.='<tr><td>'.htmlspecialchars($it['n']).'</td><td align="center">'.$it['q'].'</td>'
                       .'<td align="right">R$ '.number_format($it['p'],2,',','.').'</td>'
                       .'<td align="right">R$ '.number_format($it['s'],2,',','.').'</td></tr>';
            $orderHtml='<!DOCTYPE html><html><head><meta charset="UTF-8"><style>body{font-family:Arial,sans-serif;font-size:12px;padding:20px}'
                .'h2{color:#1a6cf6}table{width:100%;border-collapse:collapse}th{background:#1a6cf6;color:#fff;padding:6px 8px;text-align:left}'
                .'td{padding:5px 8px;border-bottom:1px solid #eee}.tot{font-weight:700;color:#1a6cf6}'
                .'.pix{background:#e8f5e9;border:1px solid #a5d6a7;border-radius:6px;padding:10px;margin-top:12px}</style></head><body>'
                .'<h2>'.htmlspecialchars($cnome).'</h2><p style="color:#888">Pedido #'.$proto.' — '.date('d/m/Y H:i').'</p>'
                .'<p><b>Cliente:</b> '.htmlspecialchars($nCli).($end?' | <b>Entrega:</b> '.htmlspecialchars($end):'').($obs?' | <b>Obs:</b> '.htmlspecialchars($obs):'').'</p>'
                .'<table><tr><th>Produto</th><th>Qtd</th><th>Preço</th><th>Total</th></tr>'.$rows2
                .'<tr><td colspan="3" class="tot" align="right">TOTAL</td><td class="tot" align="right">R$ '.number_format($total,2,',','.').'</td></tr></table>'
                .($pixKey?'<div class="pix"><b>💳 PIX:</b> '.htmlspecialchars($pixKey).' | R$ '.number_format($total,2,',','.').'<br><small>Envie o comprovante após pagar.</small></div>':'')
                .'</body></html>';
            $orderNum=$proto; $orderTotal=$total;
        }
    }

    // ── Salva e envia ─────────────────────────────────────────
    $ins('messages',['company_id'=>$cid,'conversation_id'=>$conv['id'],'contact_id'=>$contact['id'],
        'origin'=>'ai','type'=>'text','content'=>$replyFinal,'content_text'=>$replyFinal,'sent_at'=>date('Y-m-d H:i:s')]);
    $pdo->prepare("UPDATE contacts SET last_message=?,last_message_at=NOW() WHERE id=?")
        ->execute([mb_substr($replyFinal,0,500),$contact['id']]);

    $zapiText($phone, $replyFinal);
    @file_put_contents($logFile, date('Y-m-d H:i:s')." REPLY SENT: ".mb_substr($replyFinal,0,80)."\n", FILE_APPEND);

    if ($orderHtml && $orderNum && !empty($orderId)) {
        sleep(1);

        // ── Gerar PDF profissional via endpoint interno ──────────
        $pdfHtml = null;
        if ($orderId) {
            $oData = $row("SELECT * FROM orders WHERE id=? AND company_id=?",[$orderId,$cid]);
            if ($oData) {
                $oItems = $rows("SELECT * FROM order_items WHERE order_id=? ORDER BY id",[$orderId]);
                $cnomePdf = $row("SELECT name, address FROM companies WHERE id=? LIMIT 1",[$cid]);
                $cnamePdf = htmlspecialchars($cnomePdf['name'] ?? 'Loja');

                $subPdf = 0;
                foreach ($oItems as $it) $subPdf += (float)$it['subtotal'];
                $frtPdf = (float)($oData['freight_amount'] ?? 0);
                $totPdf = $subPdf + $frtPdf;

                $rowsPdf = '';
                foreach ($oItems as $i => $it) {
                    $nn = $i + 1;
                    $rowsPdf .= "<tr><td style='text-align:center'>{$nn}</td><td>".htmlspecialchars($it['product_code'] ?? '')."</td>"
                        ."<td>".htmlspecialchars($it['description'])."</td>"
                        ."<td style='text-align:center'>".rtrim(rtrim(number_format((float)$it['quantity'],3,',','.'),'0'),',')."</td>"
                        ."<td style='text-align:right'>R$ ".number_format((float)$it['unit_price'],2,',','.')."</td>"
                        ."<td style='text-align:right'>R$ ".number_format((float)$it['subtotal'],2,',','.')."</td></tr>";
                }

                $ordDate = $oData['order_date'] ? date('d/m/Y',strtotime($oData['order_date'])) : date('d/m/Y');
                $estDel = $oData['estimated_delivery'] ? date('d/m/Y',strtotime($oData['estimated_delivery'])) : '–';

                $pdfHtml = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>'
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
                    .'.pix{background:#e8f5e9;border:1px solid #a5d6a7;border-radius:6px;padding:10px;margin-top:12px}'
                    .'.footer{margin-top:30px;padding-top:12px;border-top:1px solid #ddd;text-align:center;font-size:10px;color:#999}'
                    .'</style></head><body>'
                    ."<div class='header'><div><h1>{$cnamePdf}</h1><p style='font-size:11px;color:#666'>".htmlspecialchars($cnomePdf['address'] ?? '')."</p></div>"
                    ."<div><div class='num'>".htmlspecialchars($orderNum)."</div><div class='dt'>Data: {$ordDate}</div><div class='dt'>Previsão entrega: {$estDel}</div></div></div>"
                    ."<div class='info'>"
                    ."<div class='info-box'><h3>Cliente</h3><p><strong>".htmlspecialchars($oData['customer_name'] ?? '–')."</strong></p><p>Tel: ".htmlspecialchars($oData['customer_phone'] ?? '–')."</p></div>"
                    ."<div class='info-box'><h3>Entrega</h3><p>".htmlspecialchars($oData['shipping_address'] ?? 'Retirada na loja')."</p></div></div>"
                    ."<table><thead><tr><th style='width:30px;text-align:center'>#</th><th style='width:80px'>Código</th><th>Descrição</th><th style='width:60px;text-align:center'>Qtd</th><th style='width:90px;text-align:right'>Unit.</th><th style='width:90px;text-align:right'>Total</th></tr></thead><tbody>{$rowsPdf}</tbody></table>"
                    ."<table class='totals'><tr><td>Subtotal</td><td style='text-align:right'>R$ ".number_format($subPdf,2,',','.')."</td></tr>"
                    ."<tr><td>Frete</td><td style='text-align:right'>R$ ".number_format($frtPdf,2,',','.')."</td></tr>"
                    ."<tr class='grand'><td>TOTAL</td><td style='text-align:right'>R$ ".number_format($totPdf,2,',','.')."</td></tr></table>"
                    .($pixKey ? "<div class='pix'><strong>💳 PIX:</strong> ".htmlspecialchars($pixKey)." | R$ ".number_format($totPdf,2,',','.')."<br><small>Envie o comprovante após pagar.</small></div>" : '')
                    .($oData['notes'] ? "<p style='margin-top:10px;font-size:11px'><strong>Obs:</strong> ".htmlspecialchars($oData['notes'])."</p>" : '')
                    ."<div class='footer'>Documento gerado em ".date('d/m/Y H:i')." — {$cnamePdf}</div>"
                    .'</body></html>';
            }
        }

        // ── Enviar comprovante via Z-API ─────────────────────────
        $htmlToSend = $pdfHtml ?: $orderHtml;
        $ch3 = curl_init($zurl.'/send-document/html');
        curl_setopt_array($ch3,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
            CURLOPT_POSTFIELDS=>json_encode(['phone'=>$phone,
                'base64'=>'data:text/html;base64,'.base64_encode($htmlToSend),
                'fileName'=>'Pedido_'.$orderNum.'.html',
                'caption'=>"📋 *Pedido #$orderNum*\n💰 Total: R$ ".number_format($orderTotal,2,',','.')."\n📅 Previsão: ".($estDel ?? '–')."\nGuarde este comprovante!"]),
            CURLOPT_HTTPHEADER=>$zhdrs,CURLOPT_TIMEOUT=>15,CURLOPT_SSL_VERIFYPEER=>false]);
        curl_exec($ch3); curl_close($ch3);
        @file_put_contents($logFile, date('Y-m-d H:i:s')." PDF SENT: {$orderNum} to {$phone}\n", FILE_APPEND);

        // ── Encerrar conversa automaticamente ────────────────────
        sleep(2);
        $farewell = $guide['farewell_message'] ?? '';
        if (!$farewell) $farewell = "Foi um prazer te atender! 😊 A Casa dos Pisos está sempre à disposição! 🏗️❤️";
        $zapiText($phone, $farewell);

        // Salvar mensagem de despedida
        $ins('messages',['company_id'=>$cid,'conversation_id'=>$conv['id'],'contact_id'=>$contact['id'],
            'origin'=>'ai','type'=>'text','content'=>$farewell,'content_text'=>$farewell,'sent_at'=>date('Y-m-d H:i:s')]);

        // Fechar a conversa
        $pdo->prepare("UPDATE conversations SET status='closed', closed_at=NOW(), closed_by='system', close_reason='order_completed' WHERE id=?")
            ->execute([$conv['id']]);
        @file_put_contents($logFile, date('Y-m-d H:i:s')." CONV CLOSED: #{$conv['id']} (pedido {$orderNum})\n", FILE_APPEND);
    }

    echo '{"ok":true}';

} catch (Throwable $ex) {
    error_log('[WH] FATAL: '.$ex->getMessage().' em '.$ex->getFile().':'.$ex->getLine());
    @file_put_contents($logFile??(__DIR__.'/storage/logs/webhook_debug.log'),
        date('Y-m-d H:i:s')." FATAL: ".$ex->getMessage()."\n", FILE_APPEND);
    // NÃO envia mensagem de erro ao cliente — apenas loga
    error_log("[WEBHOOK ERROR] " . $ex->getMessage()
        . " | numero: " . ($phone ?? 'N/A')
        . " | " . date('Y-m-d H:i:s'));
    http_response_code(200); // evita reenvio pela Z-API
    echo '{"ok":false}';
}
