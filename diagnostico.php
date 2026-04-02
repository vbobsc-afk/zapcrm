<?php
/**
 * ZapCRM - diagnostico.php
 * Acesse: https://seusite.com/diagnostico.php?token=zapcrm_diag
 */
if (($_GET['token'] ?? '') !== 'zapcrm_diag') { http_response_code(403); die('Acesso negado. Use ?token=zapcrm_diag'); }

foreach ([__DIR__.'/.env', dirname(__DIR__).'/.env'] as $ef) {
    if (!file_exists($ef)) continue;
    foreach (file($ef, FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $ln) {
        $ln = trim($ln); if (!$ln || $ln[0]==='#' || !str_contains($ln,'=')) continue;
        [$k,$v] = array_map('trim', explode('=', $ln, 2));
        if (!isset($_ENV[$k])) { $_ENV[$k]=$v; putenv("$k=$v"); }
    }
    break;
}
function ev(string $k, mixed $d=null): mixed { $v=$_ENV[$k]??getenv($k); return ($v!==false&&$v!==null&&$v!=='')?$v:$d; }

try { $pdo=new PDO('mysql:host='.ev('DB_HOST','localhost').';dbname='.ev('DB_NAME').';charset=utf8mb4',ev('DB_USER'),ev('DB_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]); $dbOk=true; $dbErr=''; }
catch(Throwable $ex){ $dbOk=false; $dbErr=$ex->getMessage(); }

$actionMsg='';
if ($dbOk && isset($_GET['close_conv'])) {
    $id=(int)$_GET['close_conv'];
    $pdo->prepare("UPDATE conversations SET status='closed',closed_at=NOW(),close_reason='diagnostico' WHERE id=?")->execute([$id]);
    $actionMsg="✅ Conversa #$id encerrada. Próximo contato criará conversa nova e limpa.";
}
if ($dbOk && isset($_GET['clear_hist'])) {
    $id=(int)$_GET['clear_hist'];
    $pdo->prepare("DELETE FROM messages WHERE conversation_id=? AND origin IN ('ai','agent')")->execute([$id]);
    $actionMsg="✅ Histórico da IA apagado na conversa #$id.";
}

$wf   = __DIR__.'/webhook.php';
$wc   = file_exists($wf) ? file_get_contents($wf) : '';
$wDate= file_exists($wf) ? date('d/m/Y H:i:s', filemtime($wf)) : '-';
$wSize= file_exists($wf) ? filesize($wf) : 0;
$wHash= file_exists($wf) ? md5_file($wf) : 'NÃO ENCONTRADO';

$checks = [
    'Busca literal (sem sinônimos)'     => str_contains($wc,'ESTRITAMENTE LITERAL'),
    'Sem tabela de sinônimos'           => !str_contains($wc,'sinonimos'),
    'Sem fallback catálogo geral'       => !str_contains($wc,'buscaGenerica'),
    'Instrução entrar em contato'       => str_contains($wc,'entrar em contato com a loja'),
    'send-presence (digitando)'         => str_contains($wc,'send-presence'),
    'temperature 0.0'                   => str_contains($wc,'0.0'),
];

$termoBusca = trim($_GET['busca'] ?? 'porcelanato');
$resultados=[]; $sqlUsado=''; $palavras=[]; $cid_busca=1;

if ($dbOk) {
    $term=$pdo->query("SELECT company_id FROM terminals WHERE active=1 LIMIT 1")->fetch();
    if ($term) $cid_busca=(int)$term['company_id'];
}

if ($dbOk && $termoBusca) {
    $stopW=['tem','nao','não','sim','ola','olá','bom','boa','dia','que','como','para','por','você','voce','qual','quais','quero','preciso','pode','favor','quanto','custa','valor','vcs','temos','meu','minha','tinha','sobre','queria','gostaria','tenho','seria','mas','ter','algum','alguma','tipo','tipos','ver','lista','mostrar','coisa','coisas','produto','produtos','item','items','itens','vende','vendem','vender','disponivel','disponível','estoque','catalogo','catálogo','oi','tarde','noite','manhã','manha','vocês','voces','suas','seus','isso','esse','esta','este','aquele','aquela','mais','menos','muito','pouco','aqui','loja','tudo','nada','bem','mal','ótimo','otimo','uns','umas','seu','sua'];
    $txtNorm=mb_strtolower(preg_replace('/[^\w\s]/u','',$termoBusca),'UTF-8');
    $palavras=array_values(array_unique(array_filter(preg_split('/\s+/u',$txtNorm),fn($w)=>mb_strlen($w,'UTF-8')>=3&&!in_array($w,$stopW))));
    if (!empty($palavras)) {
        $partes=[]; $params=[$cid_busca];
        foreach($palavras as $w){ $partes[]="(LOWER(name) LIKE ? OR LOWER(sku) LIKE ? OR LOWER(category) LIKE ? OR LOWER(brand) LIKE ?)"; $params[]="%{$w}%"; $params[]="%{$w}%"; $params[]="%{$w}%"; $params[]="%{$w}%"; }
        $where=implode(' OR ',$partes);
        $sqlUsado="WHERE company_id=$cid_busca AND active=1 AND (".implode(' OR ',array_map(fn($w)=>"name/category/brand LIKE '%$w%'",$palavras)).")";
        $st=$pdo->prepare("SELECT name,sku,category,brand,price,stock,unit FROM products WHERE company_id=? AND deleted_at IS NULL AND active=1 AND ($where) ORDER BY (stock>0) DESC, category ASC, price ASC");
        $st->execute($params);
        $resultados=$st->fetchAll();
    }
}

$convs=[];
if ($dbOk) {
    $sc=$pdo->prepare("SELECT cv.id,cv.protocol,cv.mode,cv.status,cv.updated_at,ct.name as cname,ct.phone,(SELECT COUNT(*) FROM messages WHERE conversation_id=cv.id) as n,(SELECT content_text FROM messages WHERE conversation_id=cv.id ORDER BY id DESC LIMIT 1) as last_msg FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id WHERE cv.company_id=? AND cv.status!='closed' ORDER BY cv.updated_at DESC LIMIT 20");
    $sc->execute([$cid_busca]); $convs=$sc->fetchAll();
}

$histConv=[]; $histId=(int)($_GET['hist']??0);
if ($dbOk && $histId) {
    $sh=$pdo->prepare("SELECT id,origin,type,content_text,created_at FROM messages WHERE conversation_id=? ORDER BY id ASC"); $sh->execute([$histId]); $histConv=$sh->fetchAll();
}

$logLines=[]; $logFile=__DIR__.'/storage/logs/webhook_debug.log';
if (file_exists($logFile)) { $logLines=array_slice(file($logFile,FILE_IGNORE_NEW_LINES),-60); }
?><!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ZapCRM — Diagnóstico</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Segoe UI',sans-serif;font-size:13px;background:#f0f2f8;color:#1e2d52}
.w{max-width:1100px;margin:0 auto;padding:20px}
h1{font-size:22px;font-weight:800;margin-bottom:3px}
.sub{color:#64748b;font-size:12px;margin-bottom:18px}
.card{background:#fff;border:1px solid #e2e6f0;border-radius:10px;padding:18px;margin-bottom:14px;box-shadow:0 1px 4px rgba(0,0,0,.06)}
h2{font-size:14px;font-weight:700;margin-bottom:10px;padding-bottom:7px;border-bottom:1px solid #f0f2f8}
.row{display:flex;gap:8px;align-items:center;padding:5px 0;border-bottom:1px solid #f8f9fc;font-size:12px}
.row:last-child{border-bottom:none}
.lbl{color:#64748b;width:220px;flex-shrink:0}
.val{font-weight:600}
.ok{color:#059669}.err{color:#dc2626}
.badge{display:inline-block;padding:2px 9px;border-radius:99px;font-size:11px;font-weight:700}
.bok{background:#d1fae5;color:#059669}.berr{background:#fee2e2;color:#dc2626}.bwarn{background:#fef3c7;color:#d97706}
table{width:100%;border-collapse:collapse;font-size:12px}
th{background:#f0f2f8;padding:7px 10px;text-align:left;font-weight:700;color:#64748b;font-size:11px;text-transform:uppercase}
td{padding:7px 10px;border-bottom:1px solid #f0f2f8}
tr:hover td{background:#fafbff}
.sok{color:#059669;font-weight:700}.sno{color:#dc2626}
form{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
input{padding:7px 12px;border:1px solid #e2e6f0;border-radius:6px;font-size:13px;width:280px}
.btn{padding:7px 16px;background:#1a6cf6;color:#fff;border:none;border-radius:6px;cursor:pointer;font-size:13px;font-weight:600;text-decoration:none;display:inline-block}
.btn:hover{background:#1457d4}.btr{background:#dc2626}.btr:hover{background:#b91c1c}
.bty{background:#d97706}.btg{background:#059669}.bts{background:#64748b}
.sm{padding:4px 10px;font-size:11px}
.log{background:#0f172a;color:#94a3b8;font-family:monospace;font-size:11px;padding:14px;border-radius:8px;overflow:auto;max-height:380px}
.ls{color:#fbbf24}.lr{color:#34d399}.le{color:#f87171}.lc{color:#60a5fa}
.mc{background:#e8f0fe;border-radius:8px 8px 8px 2px;padding:7px 12px;margin:4px 0;max-width:80%;font-size:12px}
.ma{background:#d1fae5;border-radius:8px 8px 2px 8px;padding:7px 12px;margin:4px 0;max-width:80%;margin-left:auto;font-size:12px}
.mh{background:#fef3c7;border-radius:8px 8px 2px 8px;padding:7px 12px;margin:4px 0;max-width:80%;margin-left:auto;font-size:12px}
.mw{display:flex;flex-direction:column}
.mm{font-size:10px;color:#94a3b8;margin-top:2px}
.am{background:#d1fae5;border:1px solid #a7f3d0;border-radius:8px;padding:12px;margin-bottom:14px;color:#065f46;font-weight:600}
.sql{background:#1e293b;color:#7dd3fc;font-family:monospace;font-size:11px;padding:10px;border-radius:6px;margin:8px 0;word-break:break-all}
.emp{color:#94a3b8;font-style:italic;padding:10px 0;text-align:center}
.checks{display:flex;flex-wrap:wrap;gap:10px;margin-top:10px}
.ck{font-size:12px}
</style>
</head>
<body><div class="w">
<h1>🔧 ZapCRM — Diagnóstico</h1>
<p class="sub">Diagnóstico em tempo real do webhook e busca de produtos</p>

<?php if($actionMsg): ?><div class="am"><?=htmlspecialchars($actionMsg)?></div><?php endif; ?>

<!-- WEBHOOK STATUS -->
<div class="card">
<h2>📁 Status do webhook.php</h2>
<div class="row"><span class="lbl">Última modificação</span><span class="val"><?=$wDate?></span></div>
<div class="row"><span class="lbl">Tamanho</span><span class="val"><?=number_format($wSize)?> bytes (<?=round($wSize/1024,1)?> KB)</span></div>
<div class="row"><span class="lbl">MD5</span><span class="val" style="font-family:monospace;font-size:11px"><?=$wHash?></span></div>
<div class="row"><span class="lbl">Banco</span><span class="val"><?=$dbOk?'<span class="badge bok">✅ Conectado</span>':'<span class="badge berr">❌ '.$dbErr.'</span>'?></span></div>
<div class="checks">
<?php foreach($checks as $label=>$ok): ?>
  <span class="ck"><?=$ok?'✅':'❌'?> <?=htmlspecialchars($label)?></span>
<?php endforeach; ?>
</div>
</div>

<!-- SIMULAÇÃO BUSCA -->
<div class="card">
<h2>🔍 Simulação de Busca (exatamente como o webhook faz)</h2>
<p style="color:#64748b;font-size:12px;margin-bottom:10px">Digite o texto que o cliente enviaria no WhatsApp:</p>
<form method="get">
  <input type="hidden" name="token" value="zapcrm_diag">
  <input type="text" name="busca" value="<?=htmlspecialchars($termoBusca)?>" placeholder="Ex: porcelanato, piso delta, rejunte...">
  <button class="btn" type="submit">🔍 Simular</button>
</form>

<div style="margin-top:12px">
<?php if(!empty($palavras)): ?>
<p style="font-size:12px;margin-bottom:8px"><strong>Palavras úteis extraídas:</strong>
<?php foreach($palavras as $p): ?><span style="background:#e8f0fe;color:#1a6cf6;padding:2px 8px;border-radius:4px;margin-right:4px;font-size:11px"><?=htmlspecialchars($p)?></span><?php endforeach; ?>
</p>
<?php endif; ?>

<?php if(empty($palavras)): ?>
<div class="emp">⚠️ Todas as palavras são stopwords. Webhook não busca nada → IA pede para o cliente especificar.</div>
<?php elseif(empty($resultados)): ?>
<div style="background:#d1fae5;border:1px solid #6ee7b7;border-radius:8px;padding:14px;font-size:13px">
  <strong>✅ NENHUM PRODUTO ENCONTRADO para "<?=htmlspecialchars($termoBusca)?>"</strong><br><br>
  O webhook enviará para a IA:<br>
  <code style="background:#fff;padding:4px 8px;border-radius:4px;display:block;margin-top:6px;font-size:12px">
    BUSCA POR "<?=htmlspecialchars($termoBusca)?>": NENHUM PRODUTO ENCONTRADO NO BANCO.<br>
    Diga ao cliente para entrar em contato com a loja.
  </code><br>
  <span style="color:#059669;font-weight:600">✅ A IA NÃO tem como inventar produtos neste cenário.</span>
</div>
<?php else: ?>
<p style="font-size:12px;margin-bottom:8px;color:#1a6cf6;font-weight:600">✅ <?=count($resultados)?> produto(s) encontrado(s) — IA mostrará SOMENTE estes:</p>
<table>
  <thead><tr><th>Nome</th><th>Categoria</th><th>Marca</th><th>Preço</th><th>Estoque</th></tr></thead>
  <tbody>
  <?php foreach($resultados as $p): ?>
  <tr>
    <td><?=htmlspecialchars($p['name'])?></td>
    <td style="color:#64748b"><?=htmlspecialchars($p['category']??'-')?></td>
    <td style="color:#64748b"><?=htmlspecialchars($p['brand']??'-')?></td>
    <td><?=$p['price']?'R$ '.number_format((float)$p['price'],2,',','.'):'–'?></td>
    <td class="<?=(int)($p['stock']??0)>0?'sok':'sno'?>"><?=(int)($p['stock']??0)?> <?=htmlspecialchars($p['unit']??'')?></td>
  </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>
</div>
</div>

<!-- CONVERSAS -->
<div class="card">
<h2>💬 Conversas Abertas</h2>
<p style="color:#dc2626;font-size:12px;margin-bottom:10px">
  ⚠️ Se uma conversa tem mensagens inventadas no histórico, <strong>encerre-a</strong>. O próximo contato criará uma nova conversa limpa.
</p>
<?php if(empty($convs)): ?>
<div class="emp">Nenhuma conversa aberta.</div>
<?php else: ?>
<table>
  <thead><tr><th>ID</th><th>Protocolo</th><th>Contato</th><th>Tel</th><th>Modo</th><th>Msgs</th><th>Última mensagem</th><th>Atualizado</th><th>Ações</th></tr></thead>
  <tbody>
  <?php foreach($convs as $c): ?>
  <tr>
    <td><?=$c['id']?></td>
    <td style="font-family:monospace;font-size:11px"><?=htmlspecialchars($c['protocol'])?></td>
    <td><?=htmlspecialchars($c['cname']??'-')?></td>
    <td style="font-family:monospace;font-size:11px"><?=htmlspecialchars($c['phone'])?></td>
    <td><span class="badge <?=$c['mode']==='ai'?'bok':'bwarn'?>"><?=$c['mode']?></span></td>
    <td><?=$c['n']?></td>
    <td style="max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:11px;color:#64748b"><?=htmlspecialchars(mb_substr($c['last_msg']??'',0,60))?></td>
    <td style="font-size:11px;color:#64748b"><?=date('d/m H:i',strtotime($c['updated_at']))?></td>
    <td style="white-space:nowrap;display:flex;gap:4px">
      <a class="btn sm" href="?token=zapcrm_diag&hist=<?=$c['id']?>#hist" style="background:#7c3aed">👁</a>
      <a class="btn sm btr" href="?token=zapcrm_diag&close_conv=<?=$c['id']?>" onclick="return confirm('Encerrar conversa #<?=$c['id']?>?')">✖</a>
      <a class="btn sm bty" href="?token=zapcrm_diag&clear_hist=<?=$c['id']?>" onclick="return confirm('Limpar histórico IA da conversa #<?=$c['id']?>?')">🗑</a>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>
</div>

<!-- HISTÓRICO -->
<?php if($histId && !empty($histConv)): ?>
<div class="card" id="hist">
<h2>📜 Histórico da Conversa #<?=$histId?></h2>
<div class="mw">
<?php foreach($histConv as $m):
  $ct=htmlspecialchars(mb_substr($m['content_text']??'',0,800));
  $ct=nl2br($ct);
  $cls=$m['origin']==='contact'?'mc':($m['origin']==='ai'?'ma':'mh');
  $lbl=$m['origin']==='contact'?'👤 Cliente':($m['origin']==='ai'?'🤖 IA':'👨 Agente');
?>
<div><div class="<?=$cls?>"><?=$ct?></div><div class="mm"><?=$lbl?> — <?=$m['created_at']?></div></div>
<?php endforeach; ?>
</div>
<div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap">
  <a class="btn btr" href="?token=zapcrm_diag&close_conv=<?=$histId?>" onclick="return confirm('Encerrar?')">✖ Encerrar conversa</a>
  <a class="btn bty" href="?token=zapcrm_diag&clear_hist=<?=$histId?>" onclick="return confirm('Limpar IA?')">🗑 Limpar histórico IA</a>
  <a class="btn bts" href="?token=zapcrm_diag">← Voltar</a>
</div>
</div>
<?php endif; ?>

<!-- LOG -->
<div class="card">
<h2>📋 Log do Webhook (últimas 60 linhas)</h2>
<?php if(empty($logLines)): ?><div class="emp">Log não encontrado.</div><?php else: ?>
<div class="log" id="lb">
<?php foreach($logLines as $line):
  $cls='';
  if(str_contains($line,'BUSCA:'))         $cls='ls';
  elseif(str_contains($line,'REPLY SENT')) $cls='lr';
  elseif(str_contains($line,'FATAL')||str_contains($line,'ERROR')) $cls='le';
  elseif(str_contains($line,'CLAUDE CALL')) $cls='lc';
?><span class="<?=$cls?>"><?=htmlspecialchars($line)?></span>
<?php endforeach; ?>
</div>
<script>var lb=document.getElementById('lb');if(lb)lb.scrollTop=lb.scrollHeight;</script>
<?php endif; ?>
</div>

<p style="text-align:center;color:#94a3b8;font-size:11px;margin-top:4px">
  ZapCRM Diagnóstico — <?=date('d/m/Y H:i:s')?> — <a href="?token=zapcrm_diag" style="color:#1a6cf6">↺ Atualizar</a>
</p>
</div></body></html>
