<?php
/**
 * olx_search.php — Busca contatos via OLX Serviços (scraping HTML)
 * Chamado por leads.html via EventSource (SSE)
 * Mesmo padrão de leads_search.php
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

// ── SSE headers PRIMEIRO ─────────────────────────────────────────────────────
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
    sse('done',  ['message' => 'Erro interno.', 'found' => 0, 'saved' => 0, 'skipped' => 0]);
    exit;
}

// ── Params ────────────────────────────────────────────────────────────────────
$query  = trim($_GET['query'] ?? '');
$where  = trim($_GET['where'] ?? '');
$limit  = min(max((int)($_GET['limit'] ?? 20), 1), 100);

if (!$query) {
    sse('error', ['message' => 'Parametro query obrigatorio.']);
    sse('done',  ['message' => 'Parametro invalido.', 'found' => 0, 'saved' => 0, 'skipped' => 0]);
    exit;
}

// ── Mapa de estados para subdomínio OLX ──────────────────────────────────────
$estadosSigla = [
    'AC'=>'ac','AL'=>'al','AP'=>'ap','AM'=>'am','BA'=>'ba','CE'=>'ce','DF'=>'df',
    'ES'=>'es','GO'=>'go','MA'=>'ma','MT'=>'mt','MS'=>'ms','MG'=>'mg','PA'=>'pa',
    'PB'=>'pb','PR'=>'pr','PE'=>'pe','PI'=>'pi','RJ'=>'rj','RN'=>'rn','RS'=>'rs',
    'RO'=>'ro','RR'=>'rr','SC'=>'sc','SP'=>'sp','SE'=>'se','TO'=>'to',
];

// ── Helper HTTP GET com headers realistas ────────────────────────────────────
function olxFetch(string $url, int $timeout = 20): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        CURLOPT_HTTPHEADER     => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language: pt-BR,pt;q=0.9,en-US;q=0.8',
            'Referer: https://www.olx.com.br/',
            'Sec-Fetch-Dest: document',
            'Sec-Fetch-Mode: navigate',
            'Sec-Fetch-Site: same-origin',
            'Connection: keep-alive',
        ],
    ]);
    $body     = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);
    return ['body' => (string)($body ?: ''), 'code' => (int)$httpCode, 'error' => $curlErr];
}

// ── Fetch com retry em caso de 403/429 ───────────────────────────────────────
function olxFetchRetry(string $url, int $maxRetries = 3): array {
    $delay = 2;
    for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
        $resp = olxFetch($url);
        if ($resp['code'] >= 200 && $resp['code'] < 400) {
            return $resp;
        }
        if ($resp['code'] === 403 || $resp['code'] === 429) {
            if ($attempt < $maxRetries) {
                sleep($delay);
                $delay = min($delay * 2, 10);
                continue;
            }
        }
        return $resp;
    }
    return $resp;
}

// ── Verificação de duplicata ─────────────────────────────────────────────────
function isDuplicate(PDO $pdo, int $cid, string $phone, string $nome, string $cidade): bool {
    if ($phone) {
        $st = $pdo->prepare('SELECT id FROM leads WHERE company_id=? AND telefone=?');
        $st->execute([$cid, $phone]);
        if ($st->fetch()) return true;
    }
    if ($nome && $cidade) {
        $st = $pdo->prepare('SELECT id FROM leads WHERE company_id=? AND nome=? AND cidade=?');
        $st->execute([$cid, $nome, $cidade]);
        if ($st->fetch()) return true;
    }
    return false;
}

// ── Salvar lead ──────────────────────────────────────────────────────────────
function saveLead(PDO $pdo, array $d): bool {
    try {
        $ins = $pdo->prepare(
            'INSERT INTO leads (company_id,nome,telefone,email,website,endereco,numero,bairro,complemento,cep,cidade,estado,
                               categoria,descricao,fonte,avaliacao,total_avaliacoes,status,place_id)
             VALUES (?,?,?,NULL,?,?,NULL,?,NULL,NULL,?,?,?,?,?,NULL,0,?,?)'
        );
        $ins->execute([
            $d['cid'], $d['nome'], $d['phone'] ?: null,
            $d['url'] ?: null, $d['endereco'] ?: null,
            $d['bairro'] ?: null,
            $d['cidade'] ?: null, $d['estado'] ?: null,
            $d['cat'] ?: null, $d['desc'] ?: null,
            'olx', 'novo', $d['placeId'] ?: null,
        ]);
        return true;
    } catch (Throwable) { return false; }
}

// ── Extrair telefones do texto ───────────────────────────────────────────────
function extractPhones(string $text): array {
    $phones = [];
    if (preg_match_all('/\(?\d{2}\)?\s?\d{4,5}[-\s]?\d{4}/', $text, $m)) {
        foreach ($m[0] as $p) {
            $clean = preg_replace('/\D/', '', $p);
            if (strlen($clean) >= 10 && strlen($clean) <= 11) {
                $phones[] = $clean;
            }
        }
    }
    return array_unique($phones);
}

// ── Construir URLs de busca OLX ──────────────────────────────────────────────
function buildOlxUrls(string $query, string $where, array $estadosSigla): array {
    $term = urlencode($query . ($where ? ' ' . $where : ''));
    $termSimple = urlencode($query);
    $urls = [];

    // URL 1: busca geral em servicos
    $urls[] = "https://www.olx.com.br/servicos?q={$term}";

    // URL 2: busca geral com categoria 16 (servicos)
    $urls[] = "https://www.olx.com.br/brasil?q={$term}&cat=16";

    // URL 3: subdominio do estado se informado
    if ($where) {
        $parts = preg_split('/[\s,]+/', trim($where));
        $lastPart = strtoupper(end($parts));
        if (isset($estadosSigla[$lastPart])) {
            $uf = $estadosSigla[$lastPart];
            $urls[] = "https://{$uf}.olx.com.br/servicos?q={$termSimple}";
        }
    }

    // URL 4: busca geral sem categoria
    $urls[] = "https://www.olx.com.br/brasil?q={$term}";

    return $urls;
}

// ── Extrair anúncios do HTML da listagem OLX ─────────────────────────────────
function parseOlxListing(string $html): array {
    $ads = [];

    // Tentar extrair do JSON embutido (__NEXT_DATA__ ou window.__APOLLO_STATE__)
    if (preg_match('/<script[^>]*id="__NEXT_DATA__"[^>]*>(.*?)<\/script>/s', $html, $m)) {
        $json = json_decode($m[1], true);
        if ($json) {
            $adList = $json['props']['pageProps']['ads'] ?? $json['props']['pageProps']['searchResult']['ads'] ?? [];
            foreach ($adList as $ad) {
                $title = $ad['subject'] ?? $ad['title'] ?? '';
                $url   = $ad['url'] ?? '';
                $loc   = '';
                $city  = '';
                $state = '';
                $bairro = '';
                if (isset($ad['location'])) {
                    $city  = $ad['location']['municipality'] ?? $ad['location']['city'] ?? '';
                    $state = $ad['location']['uf'] ?? $ad['location']['state'] ?? '';
                    $bairro = $ad['location']['neighbourhood'] ?? '';
                    $loc   = trim("{$city} - {$state}");
                }
                $price = $ad['price'] ?? '';
                $desc  = $ad['body'] ?? $ad['description'] ?? '';
                $phone = '';
                if (isset($ad['phone']) && is_array($ad['phone'])) {
                    $phone = $ad['phone']['phone'] ?? '';
                } elseif (isset($ad['phone'])) {
                    $phone = (string)$ad['phone'];
                }
                $adId = $ad['listId'] ?? $ad['id'] ?? $ad['adId'] ?? '';

                if ($title) {
                    $ads[] = [
                        'title'   => $title,
                        'url'     => $url,
                        'city'    => $city,
                        'state'   => $state,
                        'bairro'  => $bairro,
                        'desc'    => $desc,
                        'phone'   => preg_replace('/\D/', '', $phone),
                        'adId'    => $adId ? 'olx_' . $adId : '',
                    ];
                }
            }
            return $ads;
        }
    }

    // Fallback: tentar extrair via regex dos cards HTML
    // Padrão de cards OLX: <a href="https://...olx.com.br/..."> com data attributes
    if (preg_match_all('/<a[^>]+href="(https?:\/\/[^"]*olx\.com\.br\/[^"]*\.htm)"[^>]*>/i', $html, $links)) {
        $seen = [];
        foreach ($links[1] as $link) {
            if (isset($seen[$link])) continue;
            $seen[$link] = true;
            // Tentar pegar titulo proximo ao link
            $title = '';
            $pos = strpos($html, $link);
            if ($pos !== false) {
                $chunk = substr($html, $pos, 500);
                if (preg_match('/data-lurker[_-]?key="subject"[^>]*>([^<]+)/i', $chunk, $tm)) {
                    $title = trim($tm[1]);
                } elseif (preg_match('/<h[23][^>]*>([^<]+)/i', $chunk, $tm)) {
                    $title = trim($tm[1]);
                }
            }
            if (!$title) {
                // Extrair titulo do slug da URL
                if (preg_match('/\/([^\/]+)-\d+\.htm/', $link, $sm)) {
                    $title = ucwords(str_replace('-', ' ', $sm[1]));
                }
            }
            if ($title) {
                $ads[] = [
                    'title'  => $title,
                    'url'    => $link,
                    'city'   => '',
                    'state'  => '',
                    'bairro' => '',
                    'desc'   => '',
                    'phone'  => '',
                    'adId'   => 'olx_' . md5($link),
                ];
            }
        }
    }

    return $ads;
}

// ── Extrair detalhes da página individual do anúncio ─────────────────────────
function parseOlxDetail(string $html): array {
    $phone = '';
    $desc  = '';
    $nome  = '';

    // Tentar JSON embutido na página do anúncio
    if (preg_match('/<script[^>]*id="__NEXT_DATA__"[^>]*>(.*?)<\/script>/s', $html, $m)) {
        $json = json_decode($m[1], true);
        if ($json) {
            $ad = $json['props']['pageProps']['ad'] ?? [];
            if (isset($ad['phone']) && is_array($ad['phone'])) {
                $phone = preg_replace('/\D/', '', $ad['phone']['phone'] ?? '');
            } elseif (isset($ad['phone'])) {
                $phone = preg_replace('/\D/', '', (string)$ad['phone']);
            }
            $desc = $ad['body'] ?? $ad['description'] ?? '';
            $nome = $ad['subject'] ?? '';
        }
    }

    // Fallback: tentar regex no HTML
    if (!$phone) {
        $phones = extractPhones($html);
        if ($phones) $phone = $phones[0];
    }
    if (!$desc && preg_match('/<meta[^>]+name="description"[^>]+content="([^"]+)"/i', $html, $dm)) {
        $desc = html_entity_decode(trim($dm[1]));
    }

    return ['phone' => $phone, 'desc' => $desc, 'nome' => $nome];
}

// =============================================================================
// INÍCIO DA BUSCA
// =============================================================================

$fullQuery = $where ? "{$query} em {$where}" : $query;

sse('start', [
    'message' => "Buscando \"{$fullQuery}\" no OLX Serviços...",
]);

$urls = buildOlxUrls($query, $where, $estadosSigla);
$allAds = [];
$blocked = false;

foreach ($urls as $ui => $url) {
    if (count($allAds) >= $limit) break;
    if (connection_aborted()) break;

    sse('progress', [
        'message' => "Tentando URL " . ($ui + 1) . "/" . count($urls) . "...",
        'found' => count($allAds), 'saved' => 0, 'skipped' => 0, 'total' => $limit, 'pct' => 0,
    ]);

    $resp = olxFetchRetry($url);

    if ($resp['code'] === 403 || $resp['code'] === 429) {
        sse('progress', [
            'message' => "⚠️ OLX retornou HTTP {$resp['code']} (proteção anti-bot ativa). Tentando próxima URL...",
            'found' => count($allAds), 'saved' => 0, 'skipped' => 0, 'total' => $limit, 'pct' => 0,
        ]);
        $blocked = true;
        usleep(2000000); // 2s antes de tentar próxima
        continue;
    }

    if ($resp['code'] === 0 || !$resp['body']) {
        sse('progress', [
            'message' => "Falha na conexão: " . ($resp['error'] ?: "HTTP {$resp['code']}"),
            'found' => count($allAds), 'saved' => 0, 'skipped' => 0, 'total' => $limit, 'pct' => 0,
        ]);
        continue;
    }

    // Verificar se é página do Cloudflare
    if (str_contains($resp['body'], 'Attention Required') || str_contains($resp['body'], 'cf-browser-verification')) {
        sse('progress', [
            'message' => "⚠️ Cloudflare detectado nesta URL. Tentando próxima...",
            'found' => count($allAds), 'saved' => 0, 'skipped' => 0, 'total' => $limit, 'pct' => 0,
        ]);
        $blocked = true;
        usleep(2000000);
        continue;
    }

    $blocked = false;
    $ads = parseOlxListing($resp['body']);

    sse('progress', [
        'message' => "URL " . ($ui + 1) . ": " . count($ads) . " anúncios encontrados",
        'found' => count($ads), 'saved' => 0, 'skipped' => 0, 'total' => $limit, 'pct' => 0,
    ]);

    foreach ($ads as $ad) {
        if (count($allAds) >= $limit) break;
        // Deduplicar por URL/adId
        $key = $ad['adId'] ?: md5($ad['url']);
        if (!isset($allAds[$key])) {
            $allAds[$key] = $ad;
        }
    }

    if ($ui < count($urls) - 1) usleep(1500000); // 1.5s entre URLs
}

if ($blocked && empty($allAds)) {
    sse('error', [
        'message' => "O OLX está bloqueando requisições deste servidor (proteção Cloudflare/anti-bot). Isso é comum em servidores de hospedagem compartilhada. Tente novamente mais tarde ou use a busca via Google Places.",
    ]);
    sse('done', [
        'message' => "Busca OLX bloqueada pelo Cloudflare. 0 contatos encontrados.",
        'found' => 0, 'saved' => 0, 'skipped' => 0, 'total' => 0, 'pct' => 100,
    ]);
    exit;
}

$ads   = array_values($allAds);
$total = count($ads);

if ($total === 0) {
    sse('done', [
        'message' => "Nenhum anúncio encontrado para \"{$fullQuery}\" no OLX.",
        'found' => 0, 'saved' => 0, 'skipped' => 0, 'total' => 0, 'pct' => 100,
    ]);
    exit;
}

sse('progress', [
    'message' => "{$total} anúncio(s) coletados. Acessando páginas individuais e salvando...",
    'found' => $total, 'saved' => 0, 'skipped' => 0, 'total' => $total, 'pct' => 0,
]);

// ── Processar cada anúncio ───────────────────────────────────────────────────
$saved = 0; $skipped = 0; $dupes = 0;

// Extrair cidade/estado do parâmetro $where como fallback
$fallbackCidade = '';
$fallbackEstado = '';
if ($where) {
    $wp   = preg_split('/[\s,]+/', trim($where));
    $last = end($wp);
    if ($last && strlen($last) === 2 && ctype_alpha($last)) {
        $fallbackEstado = strtoupper(array_pop($wp));
    }
    $fallbackCidade = implode(' ', $wp);
}

foreach ($ads as $i => $ad) {
    if (connection_aborted()) break;

    $nome   = $ad['title'];
    $phone  = $ad['phone'] ?: '';
    $desc   = $ad['desc'] ?: '';
    $cidade = $ad['city'] ?: $fallbackCidade;
    $estado = $ad['state'] ?: $fallbackEstado;
    $bairro = $ad['bairro'] ?: '';
    $adUrl  = $ad['url'] ?: '';
    $adId   = $ad['adId'] ?: '';

    $pct = round(($i + 1) / $total * 100);

    // Acessar página individual para tentar extrair telefone e mais detalhes
    if ($adUrl) {
        keepalive();
        usleep(1500000); // delay 1.5s

        $detResp = olxFetchRetry($adUrl, 2);
        if ($detResp['code'] >= 200 && $detResp['code'] < 400 && $detResp['body']
            && !str_contains($detResp['body'], 'Attention Required')) {
            $detail = parseOlxDetail($detResp['body']);
            if (!$phone && $detail['phone']) $phone = $detail['phone'];
            if (!$desc && $detail['desc'])   $desc  = $detail['desc'];
            if ($detail['nome'])             $nome  = $detail['nome'];
        }
    }

    // Verificar duplicata
    if (isDuplicate($pdo, $cid, $phone, $nome, $cidade)) {
        $dupes++; $skipped++;
        sse('progress', [
            'message' => "Duplicado: {$nome}",
            'found' => $i+1, 'saved' => $saved, 'skipped' => $skipped, 'total' => $total, 'pct' => $pct,
        ]);
        continue;
    }

    // Salvar
    $ok = saveLead($pdo, [
        'cid'      => $cid,
        'nome'     => $nome,
        'phone'    => $phone,
        'url'      => $adUrl,
        'endereco' => '',
        'bairro'   => $bairro,
        'cidade'   => $cidade,
        'estado'   => $estado,
        'cat'      => 'Serviços OLX',
        'desc'     => mb_substr($desc, 0, 500),
        'placeId'  => $adId,
    ]);
    if ($ok) $saved++; else $skipped++;

    $detail = $phone ? " | Tel: {$phone}" : ' | Sem telefone';
    if ($cidade) $detail .= " | {$cidade}";

    sse('progress', [
        'message' => ($ok ? 'OK' : 'ERRO') . " [{$pct}%] {$nome}{$detail}",
        'found' => $i+1, 'saved' => $saved, 'skipped' => $skipped, 'total' => $total, 'pct' => $pct,
    ]);
}

sse('done', [
    'message' => "Concluído via OLX! {$saved} contatos salvos, {$dupes} duplicados de {$total} encontrados.",
    'found' => $total, 'saved' => $saved, 'skipped' => $skipped, 'total' => $total, 'pct' => 100,
]);
