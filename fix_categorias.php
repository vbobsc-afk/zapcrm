<?php
/**
 * fix_categorias.php — Corrige categorias genéricas (em inglês) dos leads já gravados no banco.
 *
 * Lógica:
 * 1. Busca leads com categorias genéricas em inglês (General Contractor, etc)
 * 2. Tenta identificar a categoria correta pelo termo buscado na sessão (lead_search_sessions.termo)
 * 3. Aplica mapeamento de tradução para categorias conhecidas
 * 4. Para tipos genéricos, usa o termo buscado pelo usuário
 *
 * Uso: php fix_categorias.php  (ou acesse via navegador com ?token=MASTER_xxx)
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

// ── Segurança básica ─────────────────────────────────────────────────────────
$isCLI = php_sapi_name() === 'cli';
if (!$isCLI) {
    header('Content-Type: text/html; charset=utf-8');
    $token = $_GET['token'] ?? '';
    if (!str_starts_with($token, 'MASTER_')) {
        echo '<h2>Acesso negado</h2><p>Use ?token=MASTER_xxx</p>';
        exit;
    }
}

// ── DB ────────────────────────────────────────────────────────────────────────
try {
    $pdo = new PDO(
        'mysql:host='.e('DB_HOST','localhost').';dbname='.e('DB_NAME').';charset=utf8mb4',
        e('DB_USER'), e('DB_PASS'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (Throwable $ex) {
    echo "Erro de banco: " . $ex->getMessage() . "\n";
    exit(1);
}

// ── Mapeamento de categorias inglês → português ──────────────────────────────
$traducao = [
    // Exatas do Google Places types
    'General Contractor'   => null, // usar termo buscado
    'general_contractor'   => null,
    'Furniture Store'      => 'Loja de Móveis',
    'furniture_store'      => 'Loja de Móveis',
    'Carpenter'            => 'Marcenaria/Carpintaria',
    'carpenter'            => 'Marcenaria/Carpintaria',
    'Electrician'          => 'Eletricista',
    'electrician'          => 'Eletricista',
    'Plumber'              => 'Encanador',
    'plumber'              => 'Encanador',
    'Painter'              => 'Pintor',
    'painter'              => 'Pintor',
    'Roofing Contractor'   => 'Telhados/Coberturas',
    'roofing_contractor'   => 'Telhados/Coberturas',
    'Moving Company'       => 'Mudanças',
    'moving_company'       => 'Mudanças',
    'Locksmith'            => 'Chaveiro',
    'locksmith'            => 'Chaveiro',
    'Hvac Contractor'      => 'Ar Condicionado',
    'HVAC Contractor'      => 'Ar Condicionado',
    'hvac_contractor'      => 'Ar Condicionado',
    'Establishment'        => null, // usar termo buscado
    'establishment'        => null,
    'Point Of Interest'    => null, // usar termo buscado
    'point_of_interest'    => null,
    // Outros comuns em inglês que podem estar no banco
    'Car Repair'           => 'Oficina Mecânica',
    'Beauty Salon'         => 'Salão de Beleza',
    'Hair Care'            => 'Cabeleireiro',
    'Real Estate Agency'   => 'Imobiliária',
    'Insurance Agency'     => 'Seguradora',
    'Travel Agency'        => 'Agência de Viagens',
    'Convenience Store'    => 'Mercadinho',
    'Department Store'     => 'Loja de Departamento',
    'Electronics Store'    => 'Loja de Eletrônicos',
    'Clothing Store'       => 'Loja de Roupas',
    'Shoe Store'           => 'Sapataria',
    'Jewelry Store'        => 'Joalheria',
    'Hardware Store'       => 'Loja de Ferramentas',
    'Pet Store'            => 'Pet Shop',
    'Book Store'           => 'Livraria',
    'Bicycle Store'        => 'Loja de Bicicletas',
    'Liquor Store'         => 'Adega',
    'Funeral Home'         => 'Funerária',
    'Fire Station'         => 'Corpo de Bombeiros',
    'Gas Station'          => 'Posto de Gasolina',
    'Shopping Mall'        => 'Shopping',
    'Bowling Alley'        => 'Boliche',
    'Amusement Park'       => 'Parque de Diversões',
    'Movie Theater'        => 'Cinema',
    'Night Club'           => 'Casa Noturna',
    'Meal Delivery'        => 'Delivery',
    'Meal Takeaway'        => 'Comida para Viagem',
    'Bus Station'          => 'Terminal de Ônibus',
    'Train Station'        => 'Estação de Trem',
    'Subway Station'       => 'Estação de Metrô',
    'Art Gallery'          => 'Galeria de Arte',
    'Tourist Attraction'   => 'Atração Turística',
    'Local Government Office' => 'Órgão Público',
    'Primary School'       => 'Escola Primária',
    'Secondary School'     => 'Escola Secundária',
    'Veterinary Care'      => 'Veterinário',
    'Car Dealer'           => 'Concessionária',
    'Car Rental'           => 'Locadora de Veículos',
    'Car Wash'             => 'Lava-Rápido',
    'City Hall'            => 'Prefeitura',
    'Post Office'          => 'Correios',
    'Taxi Stand'           => 'Ponto de Táxi',
    'Rv Park'              => 'Camping para Veículos',
    'Light Rail Station'   => 'Estação de Metrô Leve',
    'Transit Station'      => 'Terminal de Transporte',
];

// ── Buscar todos os leads com categoria para verificar ───────────────────────
$output = [];
$totalCorrigidos = 0;
$totalJaOk = 0;

// Buscar leads que têm session_id (para saber o termo buscado)
$stmt = $pdo->query('
    SELECT l.id, l.nome, l.categoria, l.session_id, s.termo
    FROM leads l
    LEFT JOIN lead_search_sessions s ON l.session_id = s.session_id
    WHERE l.categoria IS NOT NULL AND l.categoria != ""
    ORDER BY l.id
');
$leads = $stmt->fetchAll();

$updateStmt = $pdo->prepare('UPDATE leads SET categoria = ? WHERE id = ?');

foreach ($leads as $lead) {
    $catAtual = trim($lead['categoria']);
    $termo = trim($lead['termo'] ?? '');
    $novaCategoria = null;

    // Verifica se a categoria está no mapeamento de tradução
    if (isset($traducao[$catAtual])) {
        $novaCategoria = $traducao[$catAtual];
        // Se null no mapa, usa o termo buscado
        if ($novaCategoria === null && $termo) {
            $novaCategoria = ucfirst(mb_strtolower($termo));
        }
    }
    // Verifica padrões em inglês com underscores (ex: "general_contractor")
    elseif (preg_match('/^[a-z_]+$/', $catAtual) && isset($traducao[$catAtual])) {
        $novaCategoria = $traducao[$catAtual];
        if ($novaCategoria === null && $termo) {
            $novaCategoria = ucfirst(mb_strtolower($termo));
        }
    }
    // Verifica se parece ser uma categoria em inglês com formato "Word Word" que está no mapa
    elseif (preg_match('/^[A-Z][a-z]+(?: [A-Z][a-z]+)*$/', $catAtual) && isset($traducao[$catAtual])) {
        $novaCategoria = $traducao[$catAtual];
        if ($novaCategoria === null && $termo) {
            $novaCategoria = ucfirst(mb_strtolower($termo));
        }
    }

    if ($novaCategoria && $novaCategoria !== $catAtual) {
        $updateStmt->execute([$novaCategoria, $lead['id']]);
        $totalCorrigidos++;
        $output[] = "✅ #{$lead['id']} \"{$lead['nome']}\" — \"{$catAtual}\" → \"{$novaCategoria}\"";
    } else {
        $totalJaOk++;
    }
}

// ── Correção adicional: leads SEM session_id ou sem termo, que têm categoria genérica ──
// Para esses, tentar inferir pelo nome do contato/empresa
$stmtOrfaos = $pdo->query("
    SELECT l.id, l.nome, l.categoria
    FROM leads l
    WHERE l.categoria IN ('General Contractor', 'general_contractor', 'Establishment', 'establishment', 'Point Of Interest', 'point_of_interest')
    AND l.id NOT IN (
        SELECT l2.id FROM leads l2
        LEFT JOIN lead_search_sessions s ON l2.session_id = s.session_id
        WHERE s.termo IS NOT NULL AND s.termo != ''
    )
");
$orfaos = $stmtOrfaos->fetchAll();

// Palavras-chave no nome da empresa que podem indicar categoria
$inferencia = [
    'marcenaria'    => 'Marcenaria/Carpintaria',
    'carpintaria'   => 'Marcenaria/Carpintaria',
    'carpinteiro'   => 'Marcenaria/Carpintaria',
    'marceneiro'    => 'Marcenaria/Carpintaria',
    'móveis'        => 'Loja de Móveis',
    'moveis'        => 'Loja de Móveis',
    'eletricista'   => 'Eletricista',
    'elétrica'      => 'Eletricista',
    'eletrica'      => 'Eletricista',
    'encanador'     => 'Encanador',
    'hidráulica'    => 'Encanador',
    'hidraulica'    => 'Encanador',
    'pintor'        => 'Pintor',
    'pintura'       => 'Pintor',
    'telhado'       => 'Telhados/Coberturas',
    'cobertura'     => 'Telhados/Coberturas',
    'mudança'       => 'Mudanças',
    'mudanca'       => 'Mudanças',
    'frete'         => 'Mudanças',
    'chaveiro'      => 'Chaveiro',
    'ar condicionado' => 'Ar Condicionado',
    'climatização'  => 'Ar Condicionado',
    'climatizacao'  => 'Ar Condicionado',
    'refrigeração'  => 'Ar Condicionado',
    'refrigeracao'  => 'Ar Condicionado',
    'padaria'       => 'Padaria',
    'restaurante'   => 'Restaurante',
    'farmácia'      => 'Farmácia',
    'farmacia'      => 'Farmácia',
    'oficina'       => 'Oficina Mecânica',
    'mecânica'      => 'Oficina Mecânica',
    'mecanica'      => 'Oficina Mecânica',
    'salão'         => 'Salão de Beleza',
    'salao'         => 'Salão de Beleza',
    'barbearia'     => 'Barbearia',
    'barber'        => 'Barbearia',
    'academia'      => 'Academia',
    'dentista'      => 'Dentista',
    'clínica'       => 'Clínica',
    'clinica'       => 'Clínica',
    'advocacia'     => 'Advocacia',
    'advogado'      => 'Advocacia',
    'contabilidade' => 'Contabilidade',
    'contador'      => 'Contabilidade',
    'imobiliária'   => 'Imobiliária',
    'imobiliaria'   => 'Imobiliária',
    'construtora'   => 'Construção',
    'construção'    => 'Construção',
    'construcao'    => 'Construção',
    'serralheria'   => 'Serralheria',
    'serralheiro'   => 'Serralheria',
    'vidraçaria'    => 'Vidraçaria',
    'vidracaria'    => 'Vidraçaria',
    'gesso'         => 'Gesseiro',
    'drywall'       => 'Gesseiro/Drywall',
    'piscina'       => 'Piscinas',
    'jardim'        => 'Jardinagem',
    'jardinagem'    => 'Jardinagem',
    'paisagismo'    => 'Paisagismo',
    'desentupidora' => 'Desentupidora',
    'desentupimento'=> 'Desentupidora',
    'pet'           => 'Pet Shop',
    'veterinár'     => 'Veterinário',
    'veterinar'     => 'Veterinário',
    'lavanderia'    => 'Lavanderia',
    'limpeza'       => 'Limpeza',
    'segurança'     => 'Segurança',
    'seguranca'     => 'Segurança',
    'alarme'        => 'Alarmes/Segurança',
    'câmera'        => 'Câmeras/Segurança',
    'camera'        => 'Câmeras/Segurança',
    'impermeabiliza' => 'Impermeabilização',
    'dedetiza'      => 'Dedetização',
    'marmoraria'    => 'Marmoraria',
    'vidro'         => 'Vidraçaria',
    'esquadria'     => 'Esquadrias',
    'alumínio'      => 'Esquadrias de Alumínio',
    'aluminio'      => 'Esquadrias de Alumínio',
    'energia solar' => 'Energia Solar',
    'solar'         => 'Energia Solar',
    'fotovoltaica'  => 'Energia Solar',
    'elétrico'      => 'Eletricista',
    'eletrico'      => 'Eletricista',
];

foreach ($orfaos as $orfao) {
    $nomeLC = mb_strtolower($orfao['nome']);
    $catInferida = null;

    foreach ($inferencia as $palavra => $cat) {
        if (mb_strpos($nomeLC, $palavra) !== false) {
            $catInferida = $cat;
            break;
        }
    }

    if ($catInferida) {
        $updateStmt->execute([$catInferida, $orfao['id']]);
        $totalCorrigidos++;
        $output[] = "🔍 #{$orfao['id']} \"{$orfao['nome']}\" — \"{$orfao['categoria']}\" → \"{$catInferida}\" (inferido pelo nome)";
    }
}

// ── Resultado ────────────────────────────────────────────────────────────────
$resumo = "\n=== RESULTADO ===\n"
    . "Total de leads verificados: " . count($leads) . "\n"
    . "Categorias corrigidas: {$totalCorrigidos}\n"
    . "Já estavam corretas: {$totalJaOk}\n"
    . "Leads órfãos (sem sessão) com categoria genérica: " . count($orfaos) . "\n";

if ($isCLI) {
    echo implode("\n", $output) . "\n" . $resumo;
} else {
    echo '<html><head><title>Correção de Categorias</title><style>'
        . 'body{font-family:monospace;background:#0f172a;color:#e2e8f0;padding:20px;}'
        . '.ok{color:#34d399;} .fix{color:#fbbf24;} h2{color:#60a5fa;}'
        . '</style></head><body>';
    echo '<h2>Correção de Categorias dos Leads</h2>';
    echo '<pre>';
    foreach ($output as $line) {
        echo htmlspecialchars($line) . "\n";
    }
    echo htmlspecialchars($resumo);
    echo '</pre>';
    echo '<p style="color:#94a3b8;margin-top:20px">Script executado com sucesso. Você pode deletar este arquivo após uso.</p>';
    echo '</body></html>';
}
