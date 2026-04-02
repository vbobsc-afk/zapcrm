<?php
/**
 * leads_search.php — Busca inteligente de leads via Google Places + fallback OSM
 * SSE com suporte a sessões (pausar/retomar), variações automáticas e tolerância a falhas
 */

// ── Carrega .env ──────────────────────────────────────────────────────────────
foreach ([__DIR__.'/.env', dirname(__DIR__).'/.env'] as $ef) {
    if (!file_exists($ef)) continue;
    foreach (file($ef, FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $ln) {
        $ln = trim($ln);
        if (!$ln || $ln[0] === '#' || !str_contains($ln, '=')) continue;
        [$k, $v] = array_map('trim', explode('=', $ln, 2));
        if (!isset($_ENV[$k])) { $_ENV[$k] = $v; putenv("$k=$v"); }
    }
    break;
}
function e(string $k, mixed $d = null): mixed {
    $v = $_ENV[$k] ?? getenv($k);
    return ($v !== false && $v !== null && $v !== '') ? $v : $d;
}

// ── SSE headers ──────────────────────────────────────────────────────────────
@ob_end_clean();
header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
header('X-Accel-Buffering: no');
header('Connection: keep-alive');
header('Access-Control-Allow-Origin: *');
set_time_limit(0);
ini_set('max_execution_time', 0);

function sse(string $event, array $data): void {
    echo "event: {$event}\n";
    echo 'data: '.json_encode($data, JSON_UNESCAPED_UNICODE)."\n\n";
    if (ob_get_level()) ob_flush();
    flush();
}
function keepalive(): void {
    echo ": keepalive " . time() . "\n\n";
    if (ob_get_level()) ob_flush();
    flush();
}

// ── Auth ──────────────────────────────────────────────────────────────────────
$token = $_GET['token'] ?? '';
$cid   = 1;
if ($token && !str_starts_with($token, 'MASTER_')) {
    try {
        $parts = explode('.', $token);
        if (count($parts) === 3) {
            $pad     = str_repeat('=', (4 - strlen($parts[1]) % 4) % 4);
            $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/') . $pad), true);
            if ($payload) $cid = (int)($payload['company_id'] ?? 1);
        }
    } catch (Throwable) {}
}

// ── DB ────────────────────────────────────────────────────────────────────────
try {
    $pdo = new PDO(
        'mysql:host='.e('DB_HOST','localhost').';dbname='.e('DB_NAME').';charset=utf8mb4',
        e('DB_USER'), e('DB_PASS'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (Throwable $ex) {
    sse('error', ['message' => 'Erro de banco: '.$ex->getMessage()]);
    sse('done', ['tipo'=>'concluido','total_salvos'=>0,'total_pulados'=>0,'total_erros'=>0,'session_id'=>'']);
    exit;
}

// ── Params ────────────────────────────────────────────────────────────────────
$query     = trim($_GET['query'] ?? '');
$where     = trim($_GET['where'] ?? '');
$limit     = min(max((int)($_GET['limit'] ?? 20), 1), 500);
$sessionId = trim($_GET['session_id'] ?? '');
$apiKey    = e('GOOGLE_PLACES_KEY', '');

if (!$query && !$sessionId) {
    sse('error', ['message' => 'Parametro query obrigatorio.']);
    sse('done', ['tipo'=>'concluido','total_salvos'=>0,'total_pulados'=>0,'total_erros'=>0,'session_id'=>'']);
    exit;
}

// ── Helper HTTP GET com retry ────────────────────────────────────────────────
function httpGet(string $url, int $timeout = 20): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_USERAGENT      => 'ZapCRM-LeadFinder/2.0',
    ]);
    $body     = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);
    return ['body' => (string)($body ?: ''), 'code' => (int)$httpCode, 'error' => $curlErr];
}

function httpGetRetry(string $url, int $maxRetries = 3, int $timeout = 20): array {
    for ($i = 1; $i <= $maxRetries; $i++) {
        $resp = httpGet($url, $timeout);
        if ($resp['code'] === 429) {
            if ($i < $maxRetries) { sleep(10); continue; }
            return $resp;
        }
        if ($resp['code'] === 0 && $resp['error'] && $i < $maxRetries) {
            sleep(2);
            continue;
        }
        return $resp;
    }
    return $resp;
}

// ── Mapa de tipos Google/OSM para português ─────────────────────────────────
$tiposPT = [
    'accounting'=>'Contabilidade','airport'=>'Aeroporto','amusement_park'=>'Parque de Diversoes',
    'aquarium'=>'Aquario','art_gallery'=>'Galeria de Arte','atm'=>'Caixa Eletronico',
    'bakery'=>'Padaria','bank'=>'Banco','bar'=>'Bar','beauty_salon'=>'Salao de Beleza',
    'beauty'=>'Estetica','bicycle_store'=>'Loja de Bicicletas','book_store'=>'Livraria',
    'bookshop'=>'Livraria','bowling_alley'=>'Boliche','bus_station'=>'Terminal de Onibus',
    'cafe'=>'Cafeteria','campground'=>'Camping','car_dealer'=>'Concessionaria',
    'car_rental'=>'Locadora de Veiculos','car_repair'=>'Oficina Mecanica','car_wash'=>'Lava-Rapido',
    'casino'=>'Cassino','cemetery'=>'Cemiterio','church'=>'Igreja','city_hall'=>'Prefeitura',
    'cleaning'=>'Limpeza','clinic'=>'Clinica','clothing_store'=>'Loja de Roupas',
    'clothes'=>'Loja de Roupas','convenience_store'=>'Mercadinho','courthouse'=>'Forum',
    'carpenter'=>'Marceneiro','construction'=>'Construcao','craft'=>'Artesanato',
    'dentist'=>'Dentista','department_store'=>'Loja de Departamento','doctor'=>'Medico',
    'drugstore'=>'Drogaria','electrician'=>'Eletricista','electronics_store'=>'Loja de Eletronicos',
    'electronics'=>'Eletronicos','embassy'=>'Embaixada','fast_food'=>'Fast Food',
    'fire_station'=>'Corpo de Bombeiros','florist'=>'Floricultura','funeral_home'=>'Funeraria',
    'furniture_store'=>'Loja de Moveis','furniture'=>'Moveis','gas_station'=>'Posto de Gasolina',
    'fuel'=>'Posto de Gasolina','gym'=>'Academia','hair_care'=>'Cabeleireiro',
    'hairdresser'=>'Cabeleireiro','hardware_store'=>'Loja de Ferramentas','hardware'=>'Ferragens',
    'hospital'=>'Hospital','hostel'=>'Hostel','hotel'=>'Hotel','insurance_agency'=>'Seguradora',
    'jewelry_store'=>'Joalheria','jewelry'=>'Joalheria','laundry'=>'Lavanderia',
    'lawyer'=>'Advocacia','library'=>'Biblioteca','light_rail_station'=>'Estacao de Metro Leve',
    'liquor_store'=>'Adega','local_government_office'=>'Orgao Publico','locksmith'=>'Chaveiro',
    'lodging'=>'Hospedagem','mason'=>'Pedreiro','meal_delivery'=>'Delivery',
    'meal_takeaway'=>'Comida para Viagem','mosque'=>'Mesquita','movie_theater'=>'Cinema',
    'moving_company'=>'Empresa de Mudanca','museum'=>'Museu','night_club'=>'Casa Noturna',
    'optician'=>'Otica','painter'=>'Pintor','park'=>'Parque','parking'=>'Estacionamento',
    'pet_store'=>'Pet Shop','pet'=>'Pet Shop','pharmacy'=>'Farmacia',
    'physiotherapist'=>'Fisioterapia','plumber'=>'Encanador','police'=>'Delegacia',
    'post_office'=>'Correios','primary_school'=>'Escola Primaria','real_estate_agency'=>'Imobiliaria',
    'restaurant'=>'Restaurante','roofing_contractor'=>'Telhados e Coberturas',
    'rv_park'=>'Camping para Veiculos','school'=>'Escola','secondary_school'=>'Escola Secundaria',
    'shoe_store'=>'Sapataria','shoes'=>'Sapataria','shopping_mall'=>'Shopping',
    'supermarket'=>'Supermercado','spa'=>'Spa','stadium'=>'Estadio','storage'=>'Self Storage',
    'subway_station'=>'Estacao de Metro','synagogue'=>'Sinagoga','taxi_stand'=>'Ponto de Taxi',
    'tourist_attraction'=>'Atracao Turistica','train_station'=>'Estacao de Trem',
    'transit_station'=>'Terminal de Transporte','travel_agency'=>'Agencia de Viagens',
    'university'=>'Universidade','veterinary_care'=>'Veterinario','zoo'=>'Zoologico',
];
$skipTypes = ['point_of_interest','establishment','food','store','health','finance'];

// Tipos genéricos que devem usar o termo buscado pelo usuário como categoria
$tiposGenericos = ['general_contractor','establishment','point_of_interest'];

function extractCat(array $types, array $skipTypes, array $tiposPT, string $termoBuscado = '', array $tiposGenericos = []): string {
    foreach ($types as $t) {
        if (in_array($t, $tiposGenericos) && $termoBuscado) {
            return ucfirst(mb_strtolower(trim($termoBuscado)));
        }
        if (!in_array($t, $skipTypes)) return $tiposPT[$t] ?? ucwords(str_replace('_', ' ', $t));
    }
    // Se todos os types são skip/genéricos e temos termo buscado, usa ele
    if ($termoBuscado) return ucfirst(mb_strtolower(trim($termoBuscado)));
    return '';
}

// Extrai endereço estruturado via address_components do Google Places
function parseEnderecoComponents(array $components, string $where): array {
    $rua = ''; $numero = ''; $bairro = ''; $cidade = ''; $estado = ''; $cep = '';
    foreach ($components as $c) {
        $types = $c['types'] ?? [];
        $val   = $c['long_name'] ?? '';
        if (in_array('street_number', $types))                                    $numero = $val;
        elseif (in_array('route', $types))                                        $rua    = $val;
        elseif (in_array('sublocality_level_1', $types) || in_array('sublocality', $types)) $bairro = $val;
        elseif (!$bairro && in_array('neighborhood', $types))                     $bairro = $val;
        elseif (!$bairro && in_array('administrative_area_level_4', $types))       $bairro = $val;
        elseif (in_array('administrative_area_level_2', $types))                  $cidade = $val;
        elseif (!$cidade && in_array('locality', $types))                         $cidade = $val;
        elseif (in_array('administrative_area_level_1', $types))                  $estado = $c['short_name'] ?? $val;
        elseif (in_array('postal_code', $types))                                  $cep    = $val;
    }
    // Fallback cidade/estado do parâmetro $where
    if (!$cidade && $where) {
        $wp = preg_split('/[\s,]+/', trim($where));
        $last = end($wp);
        if ($last && strlen($last) === 2 && ctype_alpha($last)) $estado = strtoupper(array_pop($wp));
        $cidade = implode(' ', $wp);
    }
    return ['rua'=>$rua,'numero'=>$numero,'bairro'=>$bairro,'cidade'=>$cidade,'estado'=>$estado,'cep'=>$cep];
}

// Fallback: parseia formatted_address (string) quando não há address_components
function parseEnderecoString(string $addr, string $where): array {
    $rua = ''; $numero = ''; $bairro = ''; $cidade = ''; $estado = ''; $cep = '';
    if ($addr) {
        $parts = array_map('trim', explode(',', $addr));
        $n = count($parts);
        foreach ($parts as $p) {
            if (preg_match('/(\d{5}-?\d{3})/', $p, $m)) $cep = $m[1];
        }
        if ($n >= 1) {
            $ruaPart = $parts[0];
            // Separar rua e numero: "Rua X, 123" — a segunda parte pode conter "123 - Bairro"
            if ($n >= 2) {
                $secondPart = $parts[1];
                // Extrai apenas o numero (digitos no início), ignorando " - Bairro"
                if (preg_match('/^\s*(\d+)\s*(?:\w\b)?/', $secondPart, $mn)) {
                    $numero = trim($mn[1]);
                }
                // Se houver " - Bairro" na segunda parte, extrai o bairro
                if (preg_match('/[-\x{2013}]\s*(.+)$/u', $secondPart, $mb)) {
                    $bairro = trim($mb[1]);
                }
                $rua = trim($ruaPart);
            } else {
                $rua = trim($ruaPart);
            }
        }
        // Buscar cidade/estado no padrão "Cidade - UF"
        for ($i = 1; $i < $n; $i++) {
            if (preg_match('/^(.+?)\s*[-\x{2013}]\s*([A-Z]{2})$/u', $parts[$i], $m)) {
                $cidade = trim($m[1]); $estado = trim($m[2]);
                // Se bairro ainda vazio e há parte entre numero e cidade
                if (!$bairro && $i >= 2) {
                    $candidate = trim($parts[$i - 1]);
                    // Não pegar como bairro se for apenas um número
                    if (!preg_match('/^\d+\s*\w?$/', $candidate)) {
                        $bairro = $candidate;
                    }
                }
                break;
            }
        }
    }
    if (!$cidade && $where) {
        $wp = preg_split('/[\s,]+/', trim($where));
        $last = end($wp);
        if ($last && strlen($last) === 2 && ctype_alpha($last)) $estado = strtoupper(array_pop($wp));
        $cidade = implode(' ', $wp);
    }
    return ['rua'=>$rua,'numero'=>$numero,'bairro'=>$bairro,'cidade'=>$cidade,'estado'=>$estado,'cep'=>$cep];
}

// ── Verificação de duplicata ─────────────────────────────────────────────────
function isDuplicate(PDO $pdo, int $cid, string $placeId, string $phone): bool {
    if ($placeId) {
        $st = $pdo->prepare('SELECT id FROM leads WHERE company_id=? AND place_id=? LIMIT 1');
        $st->execute([$cid, $placeId]);
        if ($st->fetch()) return true;
    }
    if ($phone) {
        $st = $pdo->prepare('SELECT id FROM leads WHERE company_id=? AND telefone=? AND telefone!="" LIMIT 1');
        $st->execute([$cid, $phone]);
        if ($st->fetch()) return true;
    }
    return false;
}

// ── Salvar lead ──────────────────────────────────────────────────────────────
function saveLead(PDO $pdo, array $d): bool {
    try {
        $ins = $pdo->prepare(
            'INSERT INTO leads (company_id,nome,telefone,email,website,endereco,numero,bairro,complemento,cep,cidade,estado,
                               categoria,descricao,fonte,avaliacao,total_avaliacoes,status,place_id,session_id,lat,lng)
             VALUES (?,?,?,NULL,?,?,?,?,NULL,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $ins->execute([
            $d['cid'], $d['nome'], $d['phone'] ?: null,
            $d['site'] ?: null, $d['rua'] ?: null,
            $d['numero'] ?: null, $d['bairro'] ?: null,
            $d['cep'] ?: null,
            $d['cidade'] ?: null, $d['estado'] ?: null,
            $d['cat'] ?: null, $d['desc'] ?: null,
            $d['fonte'], $d['avl'], $d['totAvl'], 'novo', $d['placeId'],
            $d['sessionId'] ?: null,
            $d['lat'] ?? null, $d['lng'] ?? null,
        ]);
        return true;
    } catch (Throwable) { return false; }
}

// ── Sessão de busca ──────────────────────────────────────────────────────────
function getSession(PDO $pdo, int $cid, string $sid): ?array {
    $st = $pdo->prepare('SELECT * FROM lead_search_sessions WHERE company_id=? AND session_id=?');
    $st->execute([$cid, $sid]);
    return $st->fetch() ?: null;
}

function createSession(PDO $pdo, int $cid, string $sid, string $termo, string $cidade, int $limite): void {
    $st = $pdo->prepare('INSERT INTO lead_search_sessions (company_id,session_id,termo,cidade,limite) VALUES (?,?,?,?,?)');
    $st->execute([$cid, $sid, $termo, $cidade, $limite]);
}

function updateSession(PDO $pdo, string $sid, array $data): void {
    $sets = []; $vals = [];
    foreach ($data as $k => $v) { $sets[] = "{$k}=?"; $vals[] = $v; }
    $vals[] = $sid;
    $pdo->prepare('UPDATE lead_search_sessions SET ' . implode(',', $sets) . ' WHERE session_id=?')->execute($vals);
}

// ── Variações de busca ───────────────────────────────────────────────────────
function buildVariations(string $query, string $where): array {
    if (!$where) return ["{$query}"];
    return [
        "{$query} em {$where}",
        "{$query} {$where} centro",
        "{$query} {$where} zona norte",
        "{$query} {$where} zona sul",
        "{$query} {$where} zona leste",
        "{$query} {$where} zona oeste",
        "{$query} proximo {$where}",
        "{$query} {$where} bairro",
        "{$query} {$where} proximos a mim",
        "{$query} {$where} num raio de 10km do centro",
    ];
}

// ── Google Places Text Search ────────────────────────────────────────────────
function googleTextSearch(string $queryOrToken, string $apiKey, bool $isPageToken = false): array {
    if ($isPageToken) {
        $url = 'https://maps.googleapis.com/maps/api/place/textsearch/json?'
            . http_build_query(['pagetoken' => $queryOrToken, 'key' => $apiKey]);
    } else {
        $url = 'https://maps.googleapis.com/maps/api/place/textsearch/json?'
            . http_build_query(['query' => $queryOrToken, 'language' => 'pt-BR', 'key' => $apiKey]);
    }
    return httpGetRetry($url);
}

function googlePlaceDetails(string $placeId, string $apiKey): array {
    $url = 'https://maps.googleapis.com/maps/api/place/details/json?'
        . http_build_query([
            'place_id' => $placeId,
            'fields'   => 'name,formatted_phone_number,international_phone_number,formatted_address,address_components,website,rating,user_ratings_total,types,editorial_summary,geometry',
            'language' => 'pt-BR',
            'key'      => $apiKey,
        ]);
    return httpGetRetry($url);
}

// =============================================================================
// GERENCIAMENTO DA SESSÃO
// =============================================================================
$retomando   = false;
$totalSalvos = 0;
$totalPulados = 0;
$totalErros  = 0;
$variacaoAtual = 0;
$variacoesUsadas = [];
$pageTokenAtual = null;

// Se session_id fornecido, tenta recuperar sessão existente
if ($sessionId) {
    $sess = getSession($pdo, $cid, $sessionId);
    if ($sess && $sess['status'] === 'pausado') {
        // Retomar sessão pausada
        $retomando     = true;
        $query         = $sess['termo'];
        $where         = $sess['cidade'];
        $limit         = (int)$sess['limite'];
        $totalSalvos   = (int)$sess['total_salvos'];
        $totalPulados  = (int)$sess['total_pulados'];
        $totalErros    = (int)$sess['total_erros'];
        $pageTokenAtual = $sess['page_token_atual'] ?: null;
        $variacaoAtual = (int)$sess['variacao_atual'];
        $variacoesUsadas = $sess['variacoes_usadas'] ? json_decode($sess['variacoes_usadas'], true) : [];
        updateSession($pdo, $sessionId, ['status' => 'em_andamento']);
    } elseif ($sess && $sess['status'] === 'em_andamento') {
        // Sessão já em andamento (outro tab?) — ignora e cria nova
        $sessionId = 'sess_' . time() . '_' . bin2hex(random_bytes(4));
        createSession($pdo, $cid, $sessionId, $query, $where, $limit);
    } elseif (!$sess) {
        // Sessão nova
        createSession($pdo, $cid, $sessionId, $query, $where, $limit);
    } else {
        // Sessão concluída — cria nova
        $sessionId = 'sess_' . time() . '_' . bin2hex(random_bytes(4));
        createSession($pdo, $cid, $sessionId, $query, $where, $limit);
    }
} else {
    $sessionId = 'sess_' . time() . '_' . bin2hex(random_bytes(4));
    createSession($pdo, $cid, $sessionId, $query, $where, $limit);
}

// Registra shutdown para pausar sessão se conexão cair
register_shutdown_function(function() use ($pdo, $sessionId, &$totalSalvos, &$totalPulados, &$totalErros, &$pageTokenAtual, &$variacaoAtual, &$variacoesUsadas) {
    try {
        $sess = getSession($pdo, 1, $sessionId);
        if ($sess && $sess['status'] === 'em_andamento') {
            updateSession($pdo, $sessionId, [
                'status'           => 'pausado',
                'total_salvos'     => $totalSalvos,
                'total_pulados'    => $totalPulados,
                'total_erros'      => $totalErros,
                'page_token_atual' => $pageTokenAtual,
                'variacao_atual'   => $variacaoAtual,
                'variacoes_usadas' => json_encode($variacoesUsadas),
            ]);
        }
    } catch (Throwable) {}
});

$fullQuery = $where ? "{$query} em {$where}" : $query;

sse('inicio', [
    'tipo'      => 'inicio',
    'termo'     => $query,
    'cidade'    => $where,
    'limite'    => $limit,
    'retomando' => $retomando,
    'session_id'=> $sessionId,
    'ja_salvos' => $totalSalvos,
    'ja_pulados'=> $totalPulados,
]);

// =============================================================================
// GOOGLE PLACES API — busca inteligente com sessões
// =============================================================================
if (!$apiKey) {
    sse('error', ['message' => 'GOOGLE_PLACES_KEY nao configurada no .env']);
    updateSession($pdo, $sessionId, ['status' => 'concluido', 'total_salvos' => 0, 'total_erros' => 1]);
    sse('concluido', ['tipo'=>'concluido','total_salvos'=>0,'total_pulados'=>0,'total_erros'=>1,'session_id'=>$sessionId]);
    exit;
}

$variacoes   = buildVariations($query, $where);
$seenPlaceIds = [];
$paginaGlobal = 0;

// Começar da variação onde parou se retomando
for ($vi = $variacaoAtual; $vi < count($variacoes); $vi++) {
    if ($totalSalvos >= $limit) break;
    if (connection_aborted()) break;

    $currentQuery = $variacoes[$vi];
    $variacaoAtual = $vi;

    // Pula variações já usadas
    if (in_array($currentQuery, $variacoesUsadas) && !($vi === $variacaoAtual && $retomando && $pageTokenAtual)) {
        continue;
    }

    // Se é a primeira variação de uma retomada com pageToken, pula direto para paginação
    $usePageToken = ($retomando && $vi === $variacaoAtual && $pageTokenAtual) ? $pageTokenAtual : null;
    $retomando = false; // Reset para próximas variações

    if ($vi > 0 && !$usePageToken) {
        sse('variacao', [
            'tipo'  => 'variacao',
            'query' => $currentQuery,
            'numero'=> $vi + 1,
            'total' => count($variacoes),
        ]);
        sleep(1);
    }

    $variacoesUsadas[] = $currentQuery;

    // ── Primeira página (ou retomada via pageToken) ──────────────────────────
    $nextToken = null;

    if (!$usePageToken) {
        $res = null; $status = 'ERRO'; $resp = null;
        $backoffDelays = [5, 10, 20];
        $searchOk = false;

        for ($attempt = 0; $attempt <= 3; $attempt++) {
            if ($attempt > 0) {
                $delay = $backoffDelays[min($attempt - 1, count($backoffDelays) - 1)];
                sse('progresso', [
                    'tipo'=>'progresso','nome'=>'','telefone'=>'','acao'=>'retry',
                    'total_salvos'=>$totalSalvos,'total_pulados'=>$totalPulados,'total_erros'=>$totalErros,
                    'pct'=>0,'message'=>"⏳ Tentativa {$attempt}/3 — aguardando {$delay}s antes de tentar novamente...",
                ]);
                keepalive();
                sleep($delay);
                keepalive();
            }

            $resp   = googleTextSearch($currentQuery, $apiKey);
            $res    = $resp['body'] ? (json_decode($resp['body'], true) ?? null) : null;
            $status = $res['status'] ?? 'ERRO';

            // Conexão ok (mesmo que sem resultados)
            if ($res && $resp['code'] >= 200 && $resp['code'] < 500) {
                $searchOk = true;
                break;
            }

            // Timeout ou erro de rede — tenta novamente
            if ($resp['code'] === 0 || (!$res && $resp['code'] >= 500)) {
                sse('error', ['message' => "Falha na conexão (tentativa " . ($attempt + 1) . "/3): " . ($resp['error'] ?: "HTTP {$resp['code']}")]);
                if ($attempt < 3) continue;
            }

            // Rate limit 429 — tenta novamente com backoff
            if ($resp['code'] === 429) {
                sse('error', ['message' => "Rate limit 429 (tentativa " . ($attempt + 1) . "/3)"]);
                if ($attempt < 3) continue;
            }

            break;
        }

        // Após 3 tentativas sem sucesso: pausar sessão
        if (!$searchOk) {
            $totalErros++;
            $motivo = ($resp && $resp['code'] === 429)
                ? 'Rate limit do Google (429) após 3 tentativas. Aguarde alguns minutos.'
                : 'Falha de conexão com Google após 3 tentativas: ' . ($resp['error'] ?? "HTTP " . ($resp['code'] ?? '?'));
            sse('pausado', [
                'tipo'=>'pausado','motivo'=>$motivo,'session_id'=>$sessionId,'pode_retomar'=>true,
                'total_salvos'=>$totalSalvos,'total_pulados'=>$totalPulados,'total_erros'=>$totalErros,
            ]);
            updateSession($pdo, $sessionId, [
                'status'=>'pausado','total_salvos'=>$totalSalvos,'total_pulados'=>$totalPulados,
                'total_erros'=>$totalErros,'variacao_atual'=>$vi,'variacoes_usadas'=>json_encode($variacoesUsadas),
            ]);
            exit;
        }

        if ($status === 'REQUEST_DENIED' || $status === 'INVALID_KEY') {
            sse('pausado', ['tipo'=>'pausado','motivo'=>'Chave Google Places invalida ou sem permissao.','session_id'=>$sessionId,'pode_retomar'=>false,
                'total_salvos'=>$totalSalvos,'total_pulados'=>$totalPulados,'total_erros'=>$totalErros]);
            updateSession($pdo, $sessionId, ['status'=>'pausado','total_erros'=>$totalErros+1]);
            exit;
        }
        if ($status === 'OVER_QUERY_LIMIT') {
            sse('pausado', ['tipo'=>'pausado','motivo'=>'Limite de uso da API Google atingido. Tente novamente mais tarde.','session_id'=>$sessionId,'pode_retomar'=>true,
                'total_salvos'=>$totalSalvos,'total_pulados'=>$totalPulados,'total_erros'=>$totalErros]);
            updateSession($pdo, $sessionId, [
                'status'=>'pausado','total_salvos'=>$totalSalvos,'total_pulados'=>$totalPulados,
                'total_erros'=>$totalErros,'variacao_atual'=>$vi,'variacoes_usadas'=>json_encode($variacoesUsadas),
            ]);
            exit;
        }
        if ($status === 'ZERO_RESULTS' || empty($res['results'])) {
            continue; // tenta próxima variação
        }

        $nextToken = $res['next_page_token'] ?? null;
        $paginaGlobal++;

        sse('pagina', [
            'tipo'        => 'pagina',
            'numero'      => $paginaGlobal,
            'resultados'  => count($res['results']),
            'tem_proxima' => (bool)$nextToken,
        ]);

        // Processar resultados 1 a 1
        foreach ($res['results'] as $place) {
            if ($totalSalvos >= $limit) break;
            if (connection_aborted()) break;
            processPlace($pdo, $place, $cid, $apiKey, $where, $sessionId, $limit,
                $seenPlaceIds, $totalSalvos, $totalPulados, $totalErros,
                $tiposPT, $skipTypes, $query, $tiposGenericos);
            usleep(500000); // 0.5s entre cada
        }
    }

    // ── Paginação via next_page_token ────────────────────────────────────────
    if ($usePageToken) $nextToken = $usePageToken;

    $pagina = $usePageToken ? 1 : 1;
    while ($nextToken && $totalSalvos < $limit && $pagina < 3) {
        $pagina++;
        $paginaOk = false;

        for ($t = 1; $t <= 3; $t++) {
            keepalive();
            sleep(2); // Google exige delay antes de usar next_page_token
            keepalive();

            $moreResp   = googleTextSearch($nextToken, $apiKey, true);
            $more       = $moreResp['body'] ? (json_decode($moreResp['body'], true) ?? null) : null;
            $moreStatus = $more['status'] ?? 'ERRO';

            if ($more && !empty($more['results'])) {
                $nextToken = $more['next_page_token'] ?? null;
                $paginaOk  = true;
                $paginaGlobal++;

                // Salva token na sessão para poder retomar
                $pageTokenAtual = $nextToken;
                updateSession($pdo, $sessionId, [
                    'page_token_atual' => $nextToken,
                    'total_salvos'     => $totalSalvos,
                    'total_pulados'    => $totalPulados,
                    'variacao_atual'   => $vi,
                    'variacoes_usadas' => json_encode($variacoesUsadas),
                ]);

                sse('pagina', [
                    'tipo'        => 'pagina',
                    'numero'      => $paginaGlobal,
                    'resultados'  => count($more['results']),
                    'tem_proxima' => (bool)$nextToken,
                ]);

                foreach ($more['results'] as $place) {
                    if ($totalSalvos >= $limit) break;
                    if (connection_aborted()) break;
                    processPlace($pdo, $place, $cid, $apiKey, $where, $sessionId, $limit,
                        $seenPlaceIds, $totalSalvos, $totalPulados, $totalErros,
                        $tiposPT, $skipTypes, $query, $tiposGenericos);
                    usleep(500000);
                }
                break;
            }

            if ($moreStatus === 'INVALID_REQUEST') {
                if ($t === 3) { $nextToken = null; break; } // descarta token inválido
                continue;
            }
            break;
        }
        if (!$paginaOk) break;
    }

    // Salva progresso após cada variação
    $pageTokenAtual = null;
    updateSession($pdo, $sessionId, [
        'total_salvos'     => $totalSalvos,
        'total_pulados'    => $totalPulados,
        'total_erros'      => $totalErros,
        'page_token_atual' => null,
        'variacao_atual'   => $vi + 1,
        'variacoes_usadas' => json_encode($variacoesUsadas),
    ]);

    // Para limites baixos, não precisa de variações
    if ($limit <= 60 && $vi === 0 && $totalSalvos > 0) break;
}

// ── Conclusão ────────────────────────────────────────────────────────────────
updateSession($pdo, $sessionId, [
    'status'        => 'concluido',
    'total_salvos'  => $totalSalvos,
    'total_pulados' => $totalPulados,
    'total_erros'   => $totalErros,
]);

sse('concluido', [
    'tipo'          => 'concluido',
    'total_salvos'  => $totalSalvos,
    'total_pulados' => $totalPulados,
    'total_erros'   => $totalErros,
    'session_id'    => $sessionId,
    'message'       => "Concluido! {$totalSalvos} contatos salvos, {$totalPulados} duplicados pulados.",
]);
exit;

// =============================================================================
// FUNÇÃO: Processar um lugar individualmente
// =============================================================================
function processPlace(PDO $pdo, array $place, int $cid, string $apiKey, string $where, string $sessionId, int $limit,
    array &$seenPlaceIds, int &$totalSalvos, int &$totalPulados, int &$totalErros,
    array $tiposPT, array $skipTypes, string $termoBuscado = '', array $tiposGenericos = []): void
{
    $placeId = $place['place_id'] ?? '';
    if (!$placeId) { $totalErros++; return; }

    // Dedup na sessão atual (memória)
    if (isset($seenPlaceIds[$placeId])) return;
    $seenPlaceIds[$placeId] = true;

    $pct = $limit > 0 ? min(99, round(($totalSalvos + $totalPulados) / $limit * 100)) : 0;

    // Verificar duplicata no banco ANTES de buscar detalhes (economiza API calls)
    $nomePreliminar = $place['name'] ?? '';
    $stCheck = $pdo->prepare('SELECT id FROM leads WHERE company_id=? AND place_id=? LIMIT 1');
    $stCheck->execute([$cid, $placeId]);
    if ($stCheck->fetch()) {
        $totalPulados++;
        sse('progresso', [
            'tipo'          => 'progresso',
            'nome'          => $nomePreliminar,
            'telefone'      => '',
            'acao'          => 'pulado',
            'total_salvos'  => $totalSalvos,
            'total_pulados' => $totalPulados,
            'total_erros'   => $totalErros,
            'pct'           => $pct,
            'message'       => "⏭️ {$nomePreliminar} — já cadastrado",
        ]);
        return;
    }

    // Buscar detalhes do Google Places
    keepalive();
    $detResp = googlePlaceDetails($placeId, $apiKey);
    $det     = $detResp['body'] ? (json_decode($detResp['body'], true) ?? []) : [];
    $d       = $det['result'] ?? [];

    if (empty($d)) {
        $totalErros++;
        sse('progresso', [
            'tipo'=>'progresso','nome'=>$nomePreliminar,'telefone'=>'','acao'=>'erro',
            'total_salvos'=>$totalSalvos,'total_pulados'=>$totalPulados,'total_erros'=>$totalErros,
            'pct'=>$pct,'message'=>"❌ {$nomePreliminar} — erro ao buscar detalhes",
        ]);
        return;
    }

    $nome   = $d['name'] ?? $place['name'] ?? '';
    $phone  = preg_replace('/\D/', '', $d['international_phone_number'] ?? $d['formatted_phone_number'] ?? '');
    $addr   = $d['formatted_address'] ?? $place['formatted_address'] ?? '';
    $site   = $d['website'] ?? '';
    $avl    = isset($d['rating']) ? (float)$d['rating'] : (isset($place['rating']) ? (float)$place['rating'] : null);
    $totAvl = (int)($d['user_ratings_total'] ?? $place['user_ratings_total'] ?? 0);
    $desc   = $d['editorial_summary']['overview'] ?? '';
    $types  = $d['types'] ?? $place['types'] ?? [];

    // Prioridade 1: primaryTypeDisplayName do Google (já em português)
    $primaryDisplayName = $d['primaryTypeDisplayName'] ?? $place['primaryTypeDisplayName'] ?? '';
    if ($primaryDisplayName) {
        $cat = $primaryDisplayName;
    } else {
        $cat = extractCat($types, $skipTypes, $tiposPT, $termoBuscado, $tiposGenericos);
    }

    // Usar address_components (estruturado) com fallback para string
    $addrComponents = $d['address_components'] ?? [];
    if (!empty($addrComponents)) {
        $endP = parseEnderecoComponents($addrComponents, $where);
    } else {
        $endP = parseEnderecoString($addr, $where);
    }

    // Verificar duplicata por telefone
    if ($phone && isDuplicate($pdo, $cid, '', $phone)) {
        $totalPulados++;
        sse('progresso', [
            'tipo'=>'progresso','nome'=>$nome,'telefone'=>$phone,'acao'=>'pulado',
            'total_salvos'=>$totalSalvos,'total_pulados'=>$totalPulados,'total_erros'=>$totalErros,
            'pct'=>$pct,'message'=>"⏭️ {$nome} ({$phone}) — telefone já cadastrado",
        ]);
        return;
    }

    // Extrair coordenadas do Google Places (geometry.location)
    $geo = $d['geometry']['location'] ?? $place['geometry']['location'] ?? null;
    $lat = $geo ? ($geo['lat'] ?? null) : null;
    $lng = $geo ? ($geo['lng'] ?? null) : null;

    // Salvar lead
    $ok = saveLead($pdo, [
        'cid'=>$cid,'nome'=>$nome,'phone'=>$phone,'site'=>$site,
        'rua'=>$endP['rua'],'numero'=>$endP['numero'],'bairro'=>$endP['bairro'],
        'cep'=>$endP['cep'],'cidade'=>$endP['cidade'],'estado'=>$endP['estado'],
        'cat'=>$cat,'desc'=>$desc,'fonte'=>'google_places','avl'=>$avl,'totAvl'=>$totAvl,
        'placeId'=>$placeId,'sessionId'=>$sessionId,
        'lat'=>$lat,'lng'=>$lng,
    ]);

    if ($ok) {
        $totalSalvos++;
        $pct = min(99, round($totalSalvos / $limit * 100));
        $acao = $phone ? 'salvo' : 'salvo_sem_tel';
        $msgPrefix = $phone ? "✅" : "⚠️";
        $telInfo   = $phone ? $phone : 'sem telefone';
        sse('progresso', [
            'tipo'=>'progresso','nome'=>$nome,'telefone'=>$phone,'acao'=>$acao,
            'total_salvos'=>$totalSalvos,'total_pulados'=>$totalPulados,'total_erros'=>$totalErros,
            'pct'=>$pct,
            'message'=>"{$msgPrefix} {$nome} ({$telInfo})" . ($endP['cidade'] ? " — {$endP['cidade']}" : ''),
        ]);
    } else {
        $totalErros++;
        sse('progresso', [
            'tipo'=>'progresso','nome'=>$nome,'telefone'=>'','acao'=>'erro',
            'total_salvos'=>$totalSalvos,'total_pulados'=>$totalPulados,'total_erros'=>$totalErros,
            'pct'=>$pct,'message'=>"❌ {$nome} — erro ao salvar no banco",
        ]);
    }
}
