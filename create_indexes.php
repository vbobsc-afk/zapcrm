<?php
foreach([__DIR__.'/.env'] as $ef){
    if(!file_exists($ef))continue;
    foreach(file($ef,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $ln){
        $ln=trim($ln);if(!$ln||$ln[0]==='#')continue;
        $pos=strpos($ln,'=');if($pos===false)continue;
        $_ENV[trim(substr($ln,0,$pos))]=trim(substr($ln,$pos+1));
    }
}
$e=fn($k,$d='')=>$_ENV[$k]??$d;
header('Content-Type: text/html; charset=utf-8');

$pdo=new PDO('mysql:host='.$e('DB_HOST','localhost').';dbname='.$e('DB_NAME').';charset=utf8mb4',
    $e('DB_USER'),$e('DB_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);

$indexes=[
    "produtos por nome"   =>"CREATE INDEX IF NOT EXISTS idx_prod_name  ON products(company_id,name(100))",
    "produtos por cat"    =>"CREATE INDEX IF NOT EXISTS idx_prod_cat   ON products(company_id,category(50))",
    "produtos por sku"    =>"CREATE INDEX IF NOT EXISTS idx_prod_sku   ON products(company_id,sku(50))",
    "produtos por estoque"=>"CREATE INDEX IF NOT EXISTS idx_prod_stock ON products(company_id,stock)",
    "mensagens por conv"  =>"CREATE INDEX IF NOT EXISTS idx_msg_conv   ON messages(conversation_id,created_at)",
    "conversas por status"=>"CREATE INDEX IF NOT EXISTS idx_conv_stat  ON conversations(company_id,status,updated_at)",
    "contatos por fone"   =>"CREATE INDEX IF NOT EXISTS idx_cont_phone ON contacts(company_id,phone(20))",
    "pedidos por fone"    =>"CREATE INDEX IF NOT EXISTS idx_ord_phone  ON orders(company_id,customer_phone(20))",
    "pedidos por numero"  =>"CREATE INDEX IF NOT EXISTS idx_ord_num    ON orders(company_id,order_number(50))",
];

$results=[];
foreach($indexes as $label=>$sql){
    try{$pdo->exec($sql);$results[$label]='✅ OK';}
    catch(Exception $ex){$results[$label]='⚠️ '.$ex->getMessage();}
}

// Corrige preços errados (100x) - divide todos os preços por 100
// APENAS se o preço médio for > 10000 (sinal de que estão errados)
$avgPrice=$pdo->query("SELECT AVG(price) FROM products WHERE price IS NOT NULL AND price > 0")->fetchColumn();
$needsFix=$avgPrice>10000;
if(isset($_GET['fix_prices'])&&$needsFix){
    $pdo->exec("UPDATE products SET price=ROUND(price/100,2) WHERE price IS NOT NULL AND price>0");
    $pdo->exec("UPDATE products SET cost_price=ROUND(cost_price/100,2) WHERE cost_price IS NOT NULL AND cost_price>0");
    $results['correção de preços']='✅ Preços divididos por 100';
}
?><!DOCTYPE html><html><head><meta charset="UTF-8"><title>Índices</title>
<style>body{font-family:monospace;background:#0f172a;color:#e2e8f0;padding:20px}
.ok{color:#4ade80}.warn{color:#fbbf24}.err{color:#f87171}
.card{background:#1e293b;border-radius:8px;padding:14px;margin-bottom:10px}
.row{display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid #0f172a}
.btn{display:inline-block;padding:10px 22px;border-radius:6px;font-weight:700;text-decoration:none;color:#fff;font-family:sans-serif;font-size:13px}
</style></head><body>
<h2 style="color:#7dd3fc;margin-bottom:16px">🗄️ Índices do Banco — ZapCRM</h2>

<div class="card">
<?php foreach($results as $l=>$r): ?>
<div class="row"><span><?=$l?></span><span class="<?=str_contains($r,'✅')?'ok':'warn'?>"><?=$r?></span></div>
<?php endforeach; ?>
</div>

<div class="card">
<div class="row"><span>Preço médio atual</span><span>R$ <?=number_format($avgPrice,2,',','.')?></span></div>
<div class="row"><span>Preços parecem errados (>R$10.000)?</span>
    <span class="<?=$needsFix?'err':'ok'?>"><?=$needsFix?'⚠️ SIM — parecem 100x maiores':'✅ OK'?></span>
</div>
</div>

<?php if($needsFix&&!isset($_GET['fix_prices'])): ?>
<div class="card" style="border:1px solid #dc2626">
<p class="err" style="margin-bottom:10px">⚠️ Os preços parecem estar 100x maiores que o normal.</p>
<a href="?fix_prices=1" class="btn" style="background:#dc2626">🔧 Corrigir preços agora (÷100)</a>
</div>
<?php elseif(isset($_GET['fix_prices'])): ?>
<div class="card" style="border:1px solid #059669">
<p class="ok">✅ Preços corrigidos! <a href="/" style="color:#7dd3fc">Abrir ZapCRM</a></p>
</div>
<?php endif; ?>

<div class="card" style="background:#064e3b">
<p class="ok">✅ Índices criados! A busca da IA agora é muito mais rápida.</p>
<a href="/" class="btn" style="background:#059669;margin-top:8px;display:inline-block">🚀 Abrir ZapCRM</a>
</div>
<p style="color:#334155;font-size:11px;margin-top:10px">Delete este arquivo após usar.</p>
</body></html>
