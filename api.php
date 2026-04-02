<?php
/**
 * ZapCRM - api.php
 * Router REST completo. Todos os controllers aqui para evitar erros de path.
 */
require_once __DIR__ . '/src/Core/bootstrap.php';
require_once __DIR__ . '/src/Core/DB.php';
require_once __DIR__ . '/src/Core/Http.php';
require_once __DIR__ . '/src/Middleware/Middleware.php';
require_once __DIR__ . '/src/Services/ZapiService.php';
require_once __DIR__ . '/src/Services/ClaudeService.php';
require_once __DIR__ . '/src/Services/ImportService.php';
require_once __DIR__ . '/src/Services/BroadcastService.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: '.env('CORS_ORIGIN','*'));
header('Access-Control-Allow-Methods: GET,POST,PUT,DELETE,OPTIONS');
header('Access-Control-Allow-Headers: Authorization,Content-Type,X-Token');
if ($_SERVER['REQUEST_METHOD']==='OPTIONS'){http_response_code(204);exit;}

$req    = new Request();

// PING - testa se API está funcionando
if ($req->uri === '/api/ping' || $req->uri === '/api') {
    Response::ok([
        'status'  => 'ok',
        'uri'     => $req->uri,
        'method'  => $req->method,
        'token'   => substr($req->bearerToken(),0,20).'...',
        'server'  => [
            'AUTH' => $_SERVER['HTTP_AUTHORIZATION'] ?? 'N/A',
            'REDIR'=> $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? 'N/A',
        ],
    ]);
}
$router = new Router();
$A      = [AuthMiddleware::class];
$ADM    = [AdminMiddleware::class];
$SUP    = [SupervisorMiddleware::class];

// ═══════════════════════════════════════════════════════════
// AUTH
// ═══════════════════════════════════════════════════════════
$router->post('/api/auth/login', function(Request $req) {
    $email = trim($req->get('email',''));
    $pass  = $req->get('password','') ?: $req->get('senha','');
    if (!$email||!$pass) Response::error('E-mail e senha obrigatórios.');

    // Tenta login coringa primeiro
    $master = AuthMiddleware::verifyLogin($email,$pass);
    if ($master) {
        Response::ok(['token'=>$master['token'],'user'=>$master['payload'],'master'=>true],'Login efetuado.');
    }

    // Login pelo banco — busca por email em qualquer empresa
    $user = DB::row("SELECT u.*,c.name as company_name FROM users u JOIN companies c ON c.id=u.company_id WHERE u.email=? AND u.active=1 AND u.deleted_at IS NULL AND c.active=1 LIMIT 1",[$email]);
    if (!$user || !password_verify($pass,$user['password_hash'])) Response::error('Credenciais inválidas.',401);
    DB::run("UPDATE users SET last_login_at=NOW() WHERE id=?",[$user['id']]);
    $payload=['id'=>$user['id'],'company_id'=>$user['company_id'],'role'=>$user['role'],'name'=>$user['name'],'email'=>$user['email']];
    $token = Auth::token($payload);
    unset($user['password_hash'],$user['reset_token']);
    Response::ok(['token'=>$token,'user'=>$user],'Login efetuado.');
});

$router->get('/api/auth/me', function(Request $req){
    $u=DB::row("SELECT id,name,email,role,avatar_url,last_login_at FROM users WHERE id=? AND deleted_at IS NULL",[userId()]);
    Response::ok($u??authUser());
},$A);

$router->post('/api/auth/change-password', function(Request $req){
    $u=DB::row("SELECT * FROM users WHERE id=?",[userId()]);
    if(!$u||!password_verify($req->get('current_password',''),$u['password_hash'])) Response::error('Senha atual incorreta.');
    $new=$req->get('new_password','');
    if(strlen($new)<6) Response::error('Nova senha muito curta (mínimo 6).');
    DB::run("UPDATE users SET password_hash=? WHERE id=?",[password_hash($new,PASSWORD_BCRYPT,['cost'=>12]),userId()]);
    Response::ok(null,'Senha alterada.');
},$A);

// ═══════════════════════════════════════════════════════════
// DASHBOARD
// ═══════════════════════════════════════════════════════════
$router->get('/api/dashboard', function(Request $req){
    $cid=companyId(); $today=date('Y-m-d'); $week=date('Y-m-d',strtotime('-7 days'));
    Response::ok([
        'conversations'=>[
            'open'   =>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND status!='closed'",[$cid]),
            'today'  =>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND DATE(created_at)=?",[$cid,$today]),
            'ai'     =>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND mode='ai' AND status!='closed'",[$cid]),
            'human'  =>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND mode='human' AND status!='closed'",[$cid]),
            'waiting'=>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND status='waiting'",[$cid]),
        ],
        'messages'=>[
            'today'=>DB::val("SELECT COUNT(*) FROM messages WHERE company_id=? AND DATE(created_at)=?",[$cid,$today]),
            'week' =>DB::val("SELECT COUNT(*) FROM messages WHERE company_id=? AND DATE(created_at)>=?",[$cid,$week]),
        ],
        'contacts'=>[
            'total'   =>DB::val("SELECT COUNT(*) FROM contacts WHERE company_id=? AND deleted_at IS NULL",[$cid]),
            'new_week'=>DB::val("SELECT COUNT(*) FROM contacts WHERE company_id=? AND DATE(created_at)>=?",[$cid,$week]),
            'angry'   =>DB::val("SELECT COUNT(*) FROM conversations WHERE company_id=? AND intent='angry' AND status!='closed'",[$cid]),
        ],
        'orders'=>[
            'total'     =>DB::val("SELECT COUNT(*) FROM orders WHERE company_id=? AND deleted_at IS NULL",[$cid]),
            'pending'   =>DB::val("SELECT COUNT(*) FROM orders WHERE company_id=? AND status='pending'",[$cid]),
            'in_transit'=>DB::val("SELECT COUNT(*) FROM orders WHERE company_id=? AND status IN ('shipped','out_for_delivery')",[$cid]),
            'delivered' =>DB::val("SELECT COUNT(*) FROM orders WHERE company_id=? AND status='delivered' AND DATE(updated_at)>=?",[$cid,$week]),
        ],
        'products'=>[
            'total'    =>DB::val("SELECT COUNT(*) FROM products WHERE company_id=? AND deleted_at IS NULL AND active=1",[$cid]),
            'low_stock'=>DB::val("SELECT COUNT(*) FROM products WHERE company_id=? AND stock<=min_stock AND active=1 AND deleted_at IS NULL",[$cid]),
        ],
        'intents_chart'=>DB::rows("SELECT intent,COUNT(*) as total FROM conversations WHERE company_id=? AND DATE(created_at)>=? GROUP BY intent ORDER BY total DESC",[$cid,$week]),
        'recent_conversations'=>DB::rows("SELECT cv.id,cv.protocol,cv.status,cv.mode,cv.intent,cv.created_at,ct.name as contact_name,ct.phone,(SELECT content_text FROM messages WHERE conversation_id=cv.id ORDER BY id DESC LIMIT 1) as last_msg FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id WHERE cv.company_id=? AND cv.status!='closed' ORDER BY cv.updated_at DESC LIMIT 8",[$cid]),
        'schedules_today'=>DB::rows("SELECT s.*,ct.name as contact_name,ct.phone FROM schedules s LEFT JOIN contacts ct ON ct.id=s.contact_id WHERE s.company_id=? AND DATE(s.scheduled_at)=? AND s.status='pending' ORDER BY s.scheduled_at",[$cid,$today]),
        'notifications_count'=>DB::val("SELECT COUNT(*) FROM notifications WHERE user_id=? AND read_at IS NULL",[userId()]),
    ]);
},$A);

// ═══════════════════════════════════════════════════════════
// CONVERSAS
// ═══════════════════════════════════════════════════════════
$router->get('/api/conversations', function(Request $req){
    $cid=companyId();
    $status=$req->get('status','open'); $mode=$req->get('mode'); $search=$req->get('search'); $page=(int)$req->get('page',1);
    $where="cv.company_id=?"; $p=[$cid];
    if($status!=='all'){$where.=" AND cv.status=?";$p[]=$status;}
    if($mode){$where.=" AND cv.mode=?";$p[]=$mode;}
    if($search){$where.=" AND (ct.name LIKE ? OR ct.phone LIKE ?)";$p[]="%$search%";$p[]="%$search%";}
    $sql="SELECT cv.*,ct.name as contact_name,ct.phone,u.name as agent_name,(SELECT content_text FROM messages WHERE conversation_id=cv.id ORDER BY id DESC LIMIT 1) as last_msg,(SELECT created_at FROM messages WHERE conversation_id=cv.id ORDER BY id DESC LIMIT 1) as last_msg_at,(SELECT COUNT(*) FROM messages WHERE conversation_id=cv.id AND origin='contact' AND read_at IS NULL) as unread FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id LEFT JOIN users u ON u.id=cv.assigned_to WHERE $where ORDER BY last_msg_at DESC";
    Response::paginated(DB::paginate($sql,$p,$page,30));
},$A);

$router->get('/api/conversations/{id}', function(Request $req){
    $r=DB::row("SELECT cv.*,ct.name,ct.phone,ct.email,ct.mode as contact_mode,u.name as agent_name FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id LEFT JOIN users u ON u.id=cv.assigned_to WHERE cv.id=? AND cv.company_id=?",[(int)$_GET['id'],companyId()]);
    $r?Response::ok($r):Response::notFound();
},$A);

$router->get('/api/conversations/{id}/messages', function(Request $req){
    $id=(int)$_GET['id']; $page=(int)$req->get('page',1);
    $conv=DB::row("SELECT id FROM conversations WHERE id=? AND company_id=?",[$id,companyId()]);
    if(!$conv) Response::notFound();
    $result=DB::paginate("SELECT * FROM messages WHERE conversation_id=? ORDER BY created_at ASC",[$id],$page,60);
    DB::run("UPDATE messages SET read_at=NOW() WHERE conversation_id=? AND origin='contact' AND read_at IS NULL",[$id]);
    Response::paginated($result);
},$A);

$router->post('/api/conversations/{id}/messages', function(Request $req){
    $id=(int)$_GET['id'];
    $conv=DB::row("SELECT * FROM conversations WHERE id=? AND company_id=?",[$id,companyId()]);
    if(!$conv) Response::notFound();
    $contact=DB::row("SELECT * FROM contacts WHERE id=?",[$conv['contact_id']]);
    $terminal=$conv['terminal_id']?DB::row("SELECT * FROM terminals WHERE id=?",[$conv['terminal_id']]):null;
    if(!$terminal) Response::error('Terminal não configurado.',400);
    $type=$req->get('type','text'); $content=$req->get('content',''); $mediaUrl=$req->get('media_url','');
    $zapi=new ZapiService($terminal);
    $r=$zapi->sendByType($contact['phone'],$type,$content,$mediaUrl,$req->get('caption',''),$req->get('filename',''));
    if(($r['_code']??500)>=300) Response::error('Falha ao enviar no WhatsApp.',502,$r);
    DB::insert('messages',['company_id'=>companyId(),'conversation_id'=>$id,'contact_id'=>$contact['id'],'origin'=>'agent','type'=>$type,'content'=>$content?:$mediaUrl,'content_text'=>$content,'media_url'=>$mediaUrl?:null,'sent_at'=>date('Y-m-d H:i:s')]);
    DB::run("UPDATE contacts SET last_message=?,last_message_at=NOW() WHERE id=?",[$content?:"[$type]",$contact['id']]);
    Response::ok(null,'Mensagem enviada.');
},$A);

$router->put('/api/conversations/{id}', function(Request $req){
    $allowed=['status','mode','assigned_to','intent'];
    $data=array_intersect_key($req->body,array_flip($allowed));
    if(!$data) Response::error('Nada para atualizar.');
    DB::update('conversations',$data,"id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Atualizado.');
},$A);

$router->post('/api/conversations/{id}/close', function(Request $req){
    DB::run("UPDATE conversations SET status='closed',closed_at=NOW() WHERE id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Encerrado.');
},$A);

// ═══════════════════════════════════════════════════════════
// CONTATOS
// ═══════════════════════════════════════════════════════════
$router->get('/api/contacts', function(Request $req){
    $cid=companyId(); $search=$req->get('search'); $page=(int)$req->get('page',1);
    $where="c.company_id=? AND c.deleted_at IS NULL"; $p=[$cid];
    if($search){$where.=" AND (c.name LIKE ? OR c.phone LIKE ? OR c.email LIKE ?)";$p[]="%$search%";$p[]="%$search%";$p[]="%$search%";}
    Response::paginated(DB::paginate("SELECT c.*,u.name as agent_name FROM contacts c LEFT JOIN users u ON u.id=c.assigned_to WHERE $where ORDER BY c.last_message_at DESC",$p,$page,30));
},$A);

$router->post('/api/contacts', function(Request $req){
    $v=new Validator(); if(!$v->check($req->body,['phone'=>'required|min:10'])) Response::error('Dados inválidos.',422,$v->errors());
    $phone=preg_replace('/\D/','',trim($req->get('phone')));
    $exists=DB::row("SELECT id FROM contacts WHERE company_id=? AND phone=? AND deleted_at IS NULL",[companyId(),$phone]);
    if($exists) Response::error('Contato já cadastrado.',409);
    $id=DB::insert('contacts',['phone'=>$phone,'name'=>$req->get('name'),'email'=>$req->get('email'),'document'=>$req->get('document'),'address'=>$req->get('address'),'notes'=>$req->get('notes'),'source'=>'manual']);
    Response::ok(['id'=>$id],'Contato criado.',201);
},$A);

$router->get('/api/contacts/{id}', function(Request $req){
    $c=DB::row("SELECT * FROM contacts WHERE id=? AND company_id=? AND deleted_at IS NULL",[(int)$_GET['id'],companyId()]);
    if(!$c) Response::notFound();
    $c['orders']=DB::rows("SELECT * FROM orders WHERE customer_phone=? AND company_id=? ORDER BY created_at DESC LIMIT 10",[$c['phone'],companyId()]);
    Response::ok($c);
},$A);

$router->put('/api/contacts/{id}', function(Request $req){
    $allowed=['name','email','document','address','notes','mode','blocked','opt_out','assigned_to'];
    DB::update('contacts',array_intersect_key($req->body,array_flip($allowed)),"id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Atualizado.');
},$A);

$router->delete('/api/contacts/{id}', function(Request $req){
    DB::softDelete('contacts',"id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Removido.');
},$SUP);

// ═══════════════════════════════════════════════════════════
// PRODUTOS
// ═══════════════════════════════════════════════════════════
$router->get('/api/products', function(Request $req){
    $cid=companyId(); $page=(int)$req->get('page',1);
    $where="company_id=? AND deleted_at IS NULL"; $p=[$cid];
    $s=$req->get('search'); $cat=$req->get('category'); $low=$req->get('low_stock');
    if($s){$where.=" AND (name LIKE ? OR sku LIKE ? OR brand LIKE ?)";$p[]="%$s%";$p[]="%$s%";$p[]="%$s%";}
    if($cat){$where.=" AND category=?";$p[]=$cat;}
    if($low){$where.=" AND stock<=min_stock AND active=1";}
    $result=DB::paginate("SELECT * FROM products WHERE $where ORDER BY name",$p,$page,40);
    foreach($result['data'] as &$r){ $r['images']=json_decode($r['images']??'[]',true); $r['attributes']=json_decode($r['attributes']??'{}',true); }
    Response::paginated($result);
},$A);

$router->get('/api/products/categories', function(Request $req){
    $cats=DB::rows("SELECT DISTINCT category FROM products WHERE company_id=? AND category IS NOT NULL AND deleted_at IS NULL ORDER BY category",[companyId()]);
    Response::ok(array_column($cats,'category'));
},$A);

$router->get('/api/products/search', function(Request $req){
    $q=trim($req->get('q',''));
    if(strlen($q)<1){Response::ok([]);return;}
    $cid=companyId();
    $rows=DB::rows("SELECT id,sku,name,price,stock,unit FROM products WHERE company_id=? AND deleted_at IS NULL AND active=1 AND (name LIKE ? OR sku LIKE ? OR brand LIKE ? OR model LIKE ?) ORDER BY name LIMIT 15",
        [$cid,"%$q%","%$q%","%$q%","%$q%"]);
    Response::ok($rows);
},$A);

$router->get('/api/products/template', function(Request $req){
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="modelo_produtos.csv"');
    echo "\xEF\xBB\xBF";
    echo "sku,nome,categoria,marca,modelo,preco,custo,estoque,estoque_min,unidade,peso,dimensoes,descricao,imagens\n";
    echo "P001,Produto Exemplo,Eletrônicos,Samsung,Galaxy A54,1999.90,1200.00,50,5,un,0.185,15x8x1cm,Smartphone Android,https://img.url/foto1.jpg|https://img.url/foto2.jpg\n";
    exit;
},$A);

$router->post('/api/products/import', function(Request $req){
    if(!isset($_FILES['file'])) Response::error('Arquivo não enviado.',400);
    $f=$_FILES['file']; $dest=sys_get_temp_dir().'/'.uniqid('prod_').basename($f['name']);
    move_uploaded_file($f['tmp_name'],$dest);
    $r=ImportService::products(companyId(),$dest); @unlink($dest);
    Response::ok($r,"Importação: {$r['imported']} produtos.");
},$SUP);

$router->post('/api/products', function(Request $req){
    $v=new Validator(); if(!$v->check($req->body,['name'=>'required'])) Response::error('Nome obrigatório.',422,$v->errors());
    $data=$req->only(['sku','name','description','category','brand','model','unit','price','cost_price','stock','min_stock','weight','dimensions','featured','active']);
    $data['images']=json_encode($req->get('images',[]));
    $data['source']='manual';
    Response::ok(['id'=>DB::insert('products',$data)],'Produto criado.',201);
},$SUP);

$router->put('/api/products/{id}', function(Request $req){
    $data=$req->only(['sku','name','description','category','brand','model','unit','price','cost_price','stock','min_stock','weight','dimensions','featured','active']);
    if(isset($req->body['images'])) $data['images']=json_encode($req->body['images']);
    DB::update('products',$data,"id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Atualizado.');
},$SUP);

$router->delete('/api/products/{id}', function(Request $req){
    DB::softDelete('products',"id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Removido.');
},$SUP);

// ═══════════════════════════════════════════════════════════
// PEDIDOS / ENTREGAS
// ═══════════════════════════════════════════════════════════

// Helper: gerar número legível PED-YYYYMMDD-XXX
function generateOrderNumber(int $cid): string {
    $today = date('Ymd');
    $prefix = "PED-{$today}-";
    $last = DB::val("SELECT order_number FROM orders WHERE company_id=? AND order_number LIKE ? ORDER BY id DESC LIMIT 1", [$cid, $prefix.'%']);
    $seq = 1;
    if ($last && preg_match('/-(\d+)$/', $last, $m)) $seq = (int)$m[1] + 1;
    return $prefix . str_pad($seq, 3, '0', STR_PAD_LEFT);
}

// Helper: +2 dias úteis (pula sáb/dom)
function addBusinessDays(string $from, int $days): string {
    $dt = new DateTime($from);
    $added = 0;
    while ($added < $days) {
        $dt->modify('+1 day');
        $dow = (int)$dt->format('N'); // 6=sab, 7=dom
        if ($dow < 6) $added++;
    }
    return $dt->format('Y-m-d');
}

// Helper: salvar itens do pedido
function syncOrderItems(int $orderId, array $items): float {
    DB::run("DELETE FROM order_items WHERE order_id=?", [$orderId]);
    $subtotal = 0;
    foreach ($items as $it) {
        $desc = trim($it['description'] ?? $it['n'] ?? '');
        $qty  = (float)($it['quantity'] ?? $it['q'] ?? 0);
        $price = (float)($it['unit_price'] ?? $it['p'] ?? 0);
        if (!$desc || $qty <= 0) continue;
        $line = round($qty * $price, 2);
        DB::insert('order_items', [
            'order_id'     => $orderId,
            'product_code' => trim($it['product_code'] ?? $it['code'] ?? ''),
            'description'  => $desc,
            'quantity'     => $qty,
            'unit_price'   => $price,
            'subtotal'     => $line,
        ]);
        $subtotal += $line;
    }
    return $subtotal;
}

$router->get('/api/orders', function(Request $req){
    $cid=companyId(); $page=(int)$req->get('page',1);
    $where="company_id=? AND deleted_at IS NULL"; $p=[$cid];
    $s=$req->get('search'); $st=$req->get('status');
    if($s){$where.=" AND (order_number LIKE ? OR customer_name LIKE ? OR tracking_code LIKE ?)";$p[]="%$s%";$p[]="%$s%";$p[]="%$s%";}
    if($st){$where.=" AND status=?";$p[]=$st;}
    Response::paginated(DB::paginate("SELECT * FROM orders WHERE $where ORDER BY created_at DESC",$p,$page,30));
},$A);

$router->get('/api/orders/template', function(Request $req){
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="modelo_pedidos.csv"');
    echo "\xEF\xBB\xBF";
    echo "numero_pedido,cliente,telefone,email,status,valor,endereco,rastreio,transportadora,previsao_entrega,observacoes\n";
    echo "PED-001,João Silva,5511999998888,joao@email.com,enviado,1500.00,Rua das Flores 123 SP,BR123456789BR,SEDEX,25/12/2025,Frágil\n";
    exit;
},$A);

$router->post('/api/orders/import', function(Request $req){
    if(!isset($_FILES['file'])) Response::error('Arquivo não enviado.',400);
    $f=$_FILES['file']; $dest=sys_get_temp_dir().'/'.uniqid('ord_').basename($f['name']);
    move_uploaded_file($f['tmp_name'],$dest);
    $r=ImportService::orders(companyId(),$dest); @unlink($dest);
    Response::ok($r,"Importação: {$r['imported']} pedidos.");
},$SUP);

// Próximo número disponível
$router->get('/api/orders/next-number', function(Request $req){
    Response::ok(['order_number' => generateOrderNumber(companyId())]);
},$A);

$router->post('/api/orders', function(Request $req){
    $cid = companyId();
    $orderNum = trim($req->get('order_number',''));
    if (!$orderNum) $orderNum = generateOrderNumber($cid);

    $orderDate = $req->get('order_date') ?: date('Y-m-d');
    $estDelivery = $req->get('estimated_delivery');
    if (!$estDelivery) $estDelivery = addBusinessDays($orderDate, 2);

    $items = $req->get('items', []);
    $freight = (float)($req->get('freight_amount', 0));

    $data = $req->only(['customer_name','customer_phone','customer_email','customer_doc','status','shipping_address','tracking_code','carrier','notes']);
    $data['customer_phone'] = preg_replace('/\D/', '', $data['customer_phone'] ?? '') ?: null;
    $data['order_number']      = $orderNum;
    $data['order_date']        = $orderDate;
    $data['estimated_delivery']= $estDelivery;
    $data['freight_amount']    = $freight;
    $data['total_amount']      = 0;
    $data['items_json']        = json_encode($items, JSON_UNESCAPED_UNICODE);
    $data['source']            = 'manual';

    $id = DB::insert('orders', $data);
    $subtotal = syncOrderItems($id, $items);
    $total = $subtotal + $freight;
    DB::update('orders', ['total_amount' => $total], "id=?", [$id]);
    DB::insert('order_history', ['order_id'=>$id, 'company_id'=>$cid, 'status'=>$data['status']??'pending', 'created_by'=>userId()]);

    Response::ok(['id'=>$id, 'order_number'=>$orderNum, 'total_amount'=>$total], 'Pedido criado.', 201);
},$A);

// Helper: gerar hash público para acesso ao PDF do pedido
function orderPublicHash(int $id, string $created): string {
    return hash('sha256', $id . $created . (env('JWT_SECRET','zapcrm')));
}

// Helper: gerar HTML do pedido
function renderOrderHtml(array $o, array $items, array $company): string {
    $cname = htmlspecialchars($company['name'] ?? 'Loja');
    $subtotal = 0;
    foreach ($items as $it) $subtotal += (float)$it['subtotal'];
    $freight = (float)($o['freight_amount'] ?? 0);
    $total = $subtotal + $freight;

    $rowsHtml = '';
    foreach ($items as $i => $it) {
        $n = $i + 1;
        $rowsHtml .= "<tr><td style='text-align:center'>{$n}</td><td>".htmlspecialchars($it['product_code'] ?? '')."</td>"
            ."<td>".htmlspecialchars($it['description'])."</td>"
            ."<td style='text-align:center'>".rtrim(rtrim(number_format((float)$it['quantity'],3,',','.'),'0'),',')."</td>"
            ."<td style='text-align:right'>R$ ".number_format((float)$it['unit_price'],2,',','.')."</td>"
            ."<td style='text-align:right'>R$ ".number_format((float)$it['subtotal'],2,',','.')."</td></tr>";
    }

    $orderDate = $o['order_date'] ? date('d/m/Y', strtotime($o['order_date'])) : date('d/m/Y', strtotime($o['created_at']));
    $estDel = $o['estimated_delivery'] ? date('d/m/Y', strtotime($o['estimated_delivery'])) : '–';
    $statusMap = ['pending'=>'Pendente','confirmed'=>'Confirmado','processing'=>'Processando','shipped'=>'Enviado','out_for_delivery'=>'Saiu p/ entrega','delivered'=>'Entregue','returned'=>'Devolvido','cancelled'=>'Cancelado'];
    $stLabel = $statusMap[$o['status']] ?? $o['status'];

    return '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'
        .'*{margin:0;padding:0;box-sizing:border-box}'
        .'body{font-family:Arial,Helvetica,sans-serif;font-size:12px;color:#333;padding:30px}'
        .'@media print{body{padding:15px}}'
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
        .'.footer{margin-top:30px;padding-top:12px;border-top:1px solid #ddd;text-align:center;font-size:10px;color:#999}'
        .'@media(max-width:600px){.info{flex-direction:column;gap:10px}.header{flex-direction:column;gap:10px}}'
        .'</style></head><body>'
        ."<div class='header'><div><h1>{$cname}</h1><p style='font-size:11px;color:#666'>".htmlspecialchars($company['address'] ?? '')."</p></div>"
        ."<div><div class='num'>".htmlspecialchars($o['order_number'])."</div><div class='dt'>Data: {$orderDate}</div><div class='dt'>Previsão: {$estDel}</div><div class='dt'>Status: {$stLabel}</div></div></div>"
        ."<div class='info'>"
        ."<div class='info-box'><h3>Cliente</h3><p><strong>".htmlspecialchars($o['customer_name'] ?? '–')."</strong></p><p>Tel: ".htmlspecialchars($o['customer_phone'] ?? '–')."</p>"
        .($o['customer_email'] ? "<p>Email: ".htmlspecialchars($o['customer_email'])."</p>" : "")
        .($o['customer_doc'] ? "<p>Doc: ".htmlspecialchars($o['customer_doc'])."</p>" : "")."</div>"
        ."<div class='info-box'><h3>Entrega</h3><p>".htmlspecialchars($o['shipping_address'] ?? '–')."</p>"
        .($o['tracking_code'] ? "<p>Rastreio: <strong>".htmlspecialchars($o['tracking_code'])."</strong></p>" : "")
        .($o['carrier'] ? "<p>Transportadora: ".htmlspecialchars($o['carrier'])."</p>" : "")."</div></div>"
        ."<table><thead><tr><th style='width:30px;text-align:center'>#</th><th style='width:80px'>Código</th><th>Descrição</th><th style='width:60px;text-align:center'>Qtd</th><th style='width:90px;text-align:right'>Unit.</th><th style='width:90px;text-align:right'>Total</th></tr></thead><tbody>{$rowsHtml}</tbody></table>"
        ."<table class='totals'><tr><td>Subtotal</td><td style='text-align:right'>R$ ".number_format($subtotal,2,',','.')."</td></tr>"
        ."<tr><td>Frete</td><td style='text-align:right'>R$ ".number_format($freight,2,',','.')."</td></tr>"
        ."<tr class='grand'><td>TOTAL</td><td style='text-align:right'>R$ ".number_format($total,2,',','.')."</td></tr></table>"
        .($o['notes'] ? "<p style='margin-top:10px;font-size:11px'><strong>Observações:</strong> ".htmlspecialchars($o['notes'])."</p>" : "")
        ."<div class='footer'>Documento gerado em ".date('d/m/Y H:i')." — {$cname}</div>"
        .'</body></html>';
}

// PDF do pedido — autenticado (painel)
$router->get('/api/orders/{id}/pdf', function(Request $req){
    $id = (int)$_GET['id']; $cid = companyId();
    $o = DB::row("SELECT * FROM orders WHERE id=? AND company_id=?", [$id, $cid]);
    if (!$o) Response::notFound();
    $items = DB::rows("SELECT * FROM order_items WHERE order_id=? ORDER BY id", [$id]);
    $company = DB::row("SELECT * FROM companies WHERE id=?", [$cid]);
    $html = renderOrderHtml($o, $items, $company);
    header('Content-Type: text/html; charset=utf-8');
    header('Content-Disposition: inline; filename="'.($o['order_number'] ?? 'pedido').'.html"');
    echo $html;
    exit;
},$A);

// PDF do pedido — público via hash (link WhatsApp)
$router->get('/api/orders/{id}/view', function(Request $req){
    $id = (int)$_GET['id'];
    $hash = $_GET['h'] ?? '';
    if (!$hash) { http_response_code(403); echo 'Acesso negado.'; exit; }
    $o = DB::row("SELECT * FROM orders WHERE id=? AND deleted_at IS NULL", [$id]);
    if (!$o) { http_response_code(404); echo 'Pedido não encontrado.'; exit; }
    $expected = orderPublicHash($id, $o['created_at']);
    if (!hash_equals($expected, $hash)) { http_response_code(403); echo 'Link inválido.'; exit; }
    $items = DB::rows("SELECT * FROM order_items WHERE order_id=? ORDER BY id", [$id]);
    $company = DB::row("SELECT * FROM companies WHERE id=?", [$o['company_id']]);
    $html = renderOrderHtml($o, $items, $company);
    header('Content-Type: text/html; charset=utf-8');
    echo $html;
    exit;
}); // sem middleware — acesso público com hash

$router->get('/api/orders/{id}', function(Request $req){
    $o = DB::row("SELECT * FROM orders WHERE id=? AND company_id=?", [(int)$_GET['id'], companyId()]);
    if (!$o) Response::notFound();
    $o['items']   = DB::rows("SELECT * FROM order_items WHERE order_id=? ORDER BY id", [(int)$_GET['id']]);
    $o['history'] = DB::rows("SELECT * FROM order_history WHERE order_id=? ORDER BY created_at DESC", [(int)$_GET['id']]);
    Response::ok($o);
},$A);

$router->put('/api/orders/{id}', function(Request $req){
    $id=(int)$_GET['id']; $cid=companyId();
    $old = DB::row("SELECT status FROM orders WHERE id=? AND company_id=?", [$id, $cid]);
    if (!$old) Response::notFound();

    $data = $req->only(['status','tracking_code','carrier','estimated_delivery','delivered_at','notes','customer_name','customer_phone','total_amount','shipping_address','order_date','freight_amount']);

    $items = $req->get('items');
    if (is_array($items)) {
        $subtotal = syncOrderItems($id, $items);
        $freight = (float)($data['freight_amount'] ?? $req->get('freight_amount', 0));
        $data['total_amount'] = $subtotal + $freight;
        $data['items_json'] = json_encode($items, JSON_UNESCAPED_UNICODE);
    }

    DB::update('orders', $data, "id=? AND company_id=?", [$id, $cid]);
    if (isset($data['status']) && $data['status'] !== $old['status']) {
        DB::insert('order_history', ['order_id'=>$id, 'company_id'=>$cid, 'status'=>$data['status'], 'note'=>$req->get('status_note'), 'created_by'=>userId()]);
    }
    Response::ok(null, 'Atualizado.');
},$A);

// Enviar pedido via WhatsApp (Z-API)
$router->post('/api/orders/{id}/send-whatsapp', function(Request $req){
    $id = (int)$_GET['id']; $cid = companyId();
    $o = DB::row("SELECT * FROM orders WHERE id=? AND company_id=?", [$id, $cid]);
    if (!$o) Response::notFound();

    $phone = preg_replace('/\D/', '', $o['customer_phone'] ?? '');
    if (strlen($phone) < 10) Response::error('Telefone do cliente não informado neste pedido.', 400);

    // Buscar terminal ativo
    $terminal = DB::row("SELECT * FROM terminals WHERE company_id=? AND active=1 AND status='connected' ORDER BY id LIMIT 1", [$cid]);
    if (!$terminal) $terminal = DB::row("SELECT * FROM terminals WHERE company_id=? AND active=1 ORDER BY id LIMIT 1", [$cid]);
    if (!$terminal) Response::error('Nenhum terminal WhatsApp configurado.', 400);

    $items = DB::rows("SELECT * FROM order_items WHERE order_id=? ORDER BY id", [$id]);
    $company = DB::row("SELECT * FROM companies WHERE id=?", [$cid]);
    $cname = $company['name'] ?? 'Loja';

    // Montar resumo dos itens
    $itemLines = '';
    $subtotal = 0;
    foreach ($items as $i => $it) {
        $qty = rtrim(rtrim(number_format((float)$it['quantity'], 3, ',', '.'), '0'), ',');
        $sub = (float)$it['subtotal'];
        $subtotal += $sub;
        $itemLines .= ($i+1) . '. ' . ($it['description'] ?? $it['product_code'] ?? 'Item') . ' — ' . $qty . ' × R$ ' . number_format((float)$it['unit_price'], 2, ',', '.') . ' = R$ ' . number_format($sub, 2, ',', '.') . "\n";
    }

    $freight = (float)($o['freight_amount'] ?? 0);
    $total = $subtotal + $freight;
    $statusMap = ['pending'=>'Pendente','confirmed'=>'Confirmado','processing'=>'Processando','shipped'=>'Enviado','out_for_delivery'=>'Saiu p/ entrega','delivered'=>'Entregue','returned'=>'Devolvido','cancelled'=>'Cancelado'];
    $stLabel = $statusMap[$o['status']] ?? $o['status'];
    $estDel = $o['estimated_delivery'] ? date('d/m/Y', strtotime($o['estimated_delivery'])) : '';

    $msg = "📋 *Pedido {$o['order_number']}*\n"
         . "🏪 *{$cname}*\n"
         . "━━━━━━━━━━━━━━━\n"
         . "👤 *Cliente:* {$o['customer_name']}\n"
         . "📊 *Status:* {$stLabel}\n"
         . ($estDel ? "📅 *Previsão:* {$estDel}\n" : "")
         . ($o['shipping_address'] ? "📍 *Endereço:* {$o['shipping_address']}\n" : "")
         . ($o['tracking_code'] ? "📦 *Rastreio:* {$o['tracking_code']}\n" : "")
         . "━━━━━━━━━━━━━━━\n"
         . "📦 *Itens:*\n{$itemLines}"
         . "━━━━━━━━━━━━━━━\n"
         . "Subtotal: R$ " . number_format($subtotal, 2, ',', '.') . "\n"
         . ($freight > 0 ? "Frete: R$ " . number_format($freight, 2, ',', '.') . "\n" : "")
         . "💰 *TOTAL: R$ " . number_format($total, 2, ',', '.') . "*\n"
         . ($o['notes'] ? "\n📝 *Obs:* {$o['notes']}\n" : "")
         . "\n🔗 Visualize seu pedido completo:\n"
         . env('APP_URL') . "/api.php/api/orders/{$id}/view?h=" . orderPublicHash($id, $o['created_at']);

    $zapi = new ZapiService($terminal);
    $r = $zapi->sendText($phone, $msg);
    if (($r['_code'] ?? 500) >= 300) {
        Response::error('Falha ao enviar via WhatsApp: ' . json_encode($r), 502);
    }

    DB::insert('order_history', ['order_id'=>$id, 'company_id'=>$cid, 'status'=>$o['status'], 'note'=>'Pedido enviado via WhatsApp', 'created_by'=>userId()]);
    Response::ok(['phone'=>$phone, 'terminal'=>$terminal['name']], 'Pedido enviado via WhatsApp!');
},$A);

$router->delete('/api/orders/{id}', function(Request $req){
    DB::softDelete('orders', "id=? AND company_id=?", [(int)$_GET['id'], companyId()]);
    Response::ok(null, 'Removido.');
},$SUP);

// ═══════════════════════════════════════════════════════════
// TRANSMISSÕES
// ═══════════════════════════════════════════════════════════
$router->get('/api/broadcasts', function(Request $req){
    $page=(int)$req->get('page',1);
    Response::paginated(DB::paginate("SELECT bl.*,t.name as terminal_name,u.name as created_by_name FROM broadcast_lists bl LEFT JOIN terminals t ON t.id=bl.terminal_id LEFT JOIN users u ON u.id=bl.created_by WHERE bl.company_id=? ORDER BY bl.created_at DESC",[companyId()],$page,20));
},$A);

$router->post('/api/broadcasts', function(Request $req){
    $v=new Validator(); if(!$v->check($req->body,['name'=>'required','terminal_id'=>'required'])) Response::error('Dados inválidos.',422,$v->errors());
    $data=$req->only(['name','description','terminal_id','message_type','message_content','media_url','media_caption','filename','scheduled_at','interval_sec']);
    $data['status']=$req->get('scheduled_at')?'scheduled':'draft';
    // created_by: usa userId() mas se for 0 (master), deixa NULL para não violar FK
    $uid = userId();
    $data['created_by'] = $uid > 0 ? $uid : null;
    $id=DB::insert('broadcast_lists',$data);
    Response::ok(['id'=>$id],'Lista criada.',201);
},$SUP);

$router->get('/api/broadcasts/template', function(Request $req){
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="modelo_contatos_transmissao.csv"');
    echo "\xEF\xBB\xBF";
    echo "telefone,nome,email\n5511999998888,João Silva,joao@email.com\n5511988887777,Maria Santos,\n";
    exit;
},$A);

$router->get('/api/broadcasts/{id}', function(Request $req){
    $bl=DB::row("SELECT * FROM broadcast_lists WHERE id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    if(!$bl) Response::notFound();
    $bl['summary']=DB::rows("SELECT status,COUNT(*) as total FROM broadcast_contacts WHERE broadcast_id=? GROUP BY status",[(int)$_GET['id']]);
    Response::ok($bl);
},$A);

$router->get('/api/broadcasts/{id}/contacts', function(Request $req){
    $page=(int)$req->get('page',1);
    Response::paginated(DB::paginate("SELECT * FROM broadcast_contacts WHERE broadcast_id=? ORDER BY id",[(int)$_GET['id']],$page,50));
},$A);

$router->post('/api/broadcasts/{id}/contacts', function(Request $req){
    $id=(int)$_GET['id']; $cid=companyId();
    $phone=preg_replace('/\D/','',$req->get('phone',''));
    if(strlen($phone)<10) Response::error('Telefone inválido.');
    $c=DB::row("SELECT id,name FROM contacts WHERE company_id=? AND phone=? LIMIT 1",[$cid,$phone]);
    DB::insert('broadcast_contacts',['broadcast_id'=>$id,'company_id'=>$cid,'contact_id'=>$c['id']??null,'phone'=>$phone,'name'=>$req->get('name')??($c['name']??null),'status'=>'pending']);
    DB::run("UPDATE broadcast_lists SET total_contacts=(SELECT COUNT(*) FROM broadcast_contacts WHERE broadcast_id=?) WHERE id=?",[$id,$id]);
    Response::ok(null,'Contato adicionado.');
},$A);

$router->post('/api/broadcasts/{id}/import-contacts', function(Request $req){
    $id=(int)$_GET['id']; $cid=companyId();
    if(!isset($_FILES['file'])) Response::error('Arquivo não enviado.',400);
    $f=$_FILES['file']; $dest=sys_get_temp_dir().'/'.uniqid('bc_').basename($f['name']);
    move_uploaded_file($f['tmp_name'],$dest);
    $r=ImportService::broadcastContacts($id,$cid,$dest); @unlink($dest);
    Response::ok($r);
},$SUP);

$router->post('/api/broadcasts/{id}/import-from-terminal', function(Request $req){
    $id=(int)$_GET['id']; $cid=companyId();
    $contacts=DB::rows("SELECT * FROM contacts WHERE company_id=? AND opt_out=0 AND blocked=0 AND deleted_at IS NULL ORDER BY name",[$cid]);
    $added=0;
    foreach($contacts as $c){
        $exists=DB::val("SELECT COUNT(*) FROM broadcast_contacts WHERE broadcast_id=? AND phone=?",[$id,$c['phone']]);
        if($exists) continue;
        DB::insert('broadcast_contacts',['broadcast_id'=>$id,'company_id'=>$cid,'contact_id'=>$c['id'],'phone'=>$c['phone'],'name'=>$c['name'],'status'=>'pending']);
        $added++;
    }
    DB::run("UPDATE broadcast_lists SET total_contacts=(SELECT COUNT(*) FROM broadcast_contacts WHERE broadcast_id=?) WHERE id=?",[$id,$id]);
    Response::ok(['added'=>$added]);
},$SUP);

$router->post('/api/broadcasts/{id}/send', function(Request $req){
    $id=(int)$_GET['id']; $cid=companyId();
    $bl=DB::row("SELECT * FROM broadcast_lists WHERE id=? AND company_id=?",[$id,$cid]);
    if(!$bl) Response::notFound();
    if(!$bl['terminal_id']) Response::error('Configure um terminal antes de enviar.',400);
    $total=DB::val("SELECT COUNT(*) FROM broadcast_contacts WHERE broadcast_id=? AND status='pending'",[$id]);
    if(!$total) Response::error('Nenhum contato pendente.',400);
    DB::run("UPDATE broadcast_lists SET status='sending',scheduled_at=NULL WHERE id=?",[$id]);
    Response::ok(null,"Transmissão iniciada para $total contatos.");
},$SUP);

$router->post('/api/broadcasts/{id}/schedule', function(Request $req){
    $at=$req->get('scheduled_at'); if(!$at) Response::error('Data/hora obrigatória.');
    DB::run("UPDATE broadcast_lists SET status='scheduled',scheduled_at=? WHERE id=? AND company_id=?",[$at,(int)$_GET['id'],companyId()]);
    Response::ok(null,'Agendado.');
},$SUP);

$router->delete('/api/broadcasts/{id}', function(Request $req){
    $id=(int)$_GET['id'];
    $bl=DB::row("SELECT id FROM broadcast_lists WHERE id=? AND company_id=?",[$id,companyId()]);
    if(!$bl) Response::notFound();
    // Deleta contatos primeiro (FK)
    DB::run("DELETE FROM broadcast_contacts WHERE broadcast_id=?",[$id]);
    DB::run("DELETE FROM broadcast_lists WHERE id=? AND company_id=?",[$id,companyId()]);
    Response::ok([],'Campanha excluída.');
},$A);

$router->put('/api/broadcasts/{id}', function(Request $req){
    $id=(int)$_GET['id'];
    $bl=DB::row("SELECT id,status FROM broadcast_lists WHERE id=? AND company_id=?",[$id,companyId()]);
    if(!$bl) Response::notFound();
    // Só permite editar rascunhos, pausados e agendados
    if(!in_array($bl['status'],['draft','paused','scheduled'])) Response::error('Apenas rascunhos, pausados ou agendados podem ser editados.',422);
    $allowed=['name','description','terminal_id','message_type','message_content','media_url','media_caption','filename','scheduled_at','interval_sec'];
    // Pega apenas campos que vieram no body (não nulos)
    $body = $req->only($allowed);
    $data = array_filter($body, fn($v) => $v !== null && $v !== '');
    // media_url e message_content podem ser string vazia legítima — preserva se veio no body
    foreach(['media_url','message_content','media_caption','filename'] as $f){
        if(array_key_exists($f,$body)) $data[$f]=$body[$f];
    }
    if(empty($data)) Response::error('Nenhum dado para atualizar.',422);
    // Recalcula status se scheduled_at mudou
    $schedAt = $req->get('scheduled_at');
    if($schedAt !== null){
        $data['scheduled_at'] = $schedAt ?: null;
        $data['status'] = $schedAt ? 'scheduled' : 'draft';
    }
    $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($data)));
    $vals=array_values($data);
    $vals[]=$id; $vals[]=companyId();
    DB::run("UPDATE broadcast_lists SET {$sets} WHERE id=? AND company_id=?",$vals);
    Response::ok(['id'=>$id],'Campanha atualizada.');
},$A);

$router->post('/api/broadcasts/{id}/cancel', function(Request $req){
    $id=(int)$_GET['id'];
    DB::run("UPDATE broadcast_lists SET status='cancelled' WHERE id=? AND company_id=?",[$id,companyId()]);
    Response::ok([],'Cancelado.');
},$A);

$router->post('/api/broadcasts/{id}/pause', function(Request $req){
    DB::run("UPDATE broadcast_lists SET status='paused' WHERE id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Pausado.');
},$SUP);

// ═══════════════════════════════════════════════════════════
// AGENDA
// ═══════════════════════════════════════════════════════════
$router->get('/api/schedules', function(Request $req){
    $from=$req->get('from',date('Y-m-d')); $to=$req->get('to',date('Y-m-d',strtotime('+30 days')));
    $rows=DB::rows("SELECT s.*,ct.name as contact_name,ct.phone,u.name as agent_name,t.name as terminal_name FROM schedules s LEFT JOIN contacts ct ON ct.id=s.contact_id LEFT JOIN users u ON u.id=s.assigned_to LEFT JOIN terminals t ON t.id=s.terminal_id WHERE s.company_id=? AND DATE(s.scheduled_at) BETWEEN ? AND ? ORDER BY s.scheduled_at",[companyId(),$from,$to]);
    Response::ok($rows);
},$A);

$router->post('/api/schedules', function(Request $req){
    $v=new Validator(); if(!$v->check($req->body,['title'=>'required','scheduled_at'=>'required'])) Response::error('Título e data obrigatórios.',422,$v->errors());
    $data=$req->only(['contact_id','terminal_id','assigned_to','title','description','type','scheduled_at','recurrence','message_content','message_type','media_url']);
    $data['created_by']=userId(); $data['status']='pending';
    Response::ok(['id'=>DB::insert('schedules',$data)],'Agendado.',201);
},$A);

$router->put('/api/schedules/{id}', function(Request $req){
    DB::update('schedules',$req->only(['title','description','scheduled_at','status','message_content']),"id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Atualizado.');
},$A);

$router->delete('/api/schedules/{id}', function(Request $req){
    DB::run("UPDATE schedules SET status='cancelled' WHERE id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Cancelado.');
},$A);

// ═══════════════════════════════════════════════════════════
// DIRETRIZES IA
// ═══════════════════════════════════════════════════════════
$router->get('/api/ai-guidelines', function(Request $req){
    $g=DB::row("SELECT * FROM ai_guidelines WHERE company_id=?",[companyId()]);
    if($g&&$g['office_hours']) $g['office_hours']=json_decode($g['office_hours'],true);
    Response::ok($g);
},$A);

$router->post('/api/ai-guidelines', function(Request $req){
    $v=new Validator(); if(!$v->check($req->body,['system_prompt'=>'required'])) Response::error('System prompt obrigatório.',422,$v->errors());
    $fields=['assistant_name','system_prompt','voice_tone','max_tokens','temperature','detect_intent','auto_transfer','transfer_keywords','greeting_message','farewell_message','out_of_hours_message','check_orders','check_stock'];
    $data=array_intersect_key($req->body,array_flip($fields));
    if(isset($req->body['office_hours'])) $data['office_hours']=json_encode($req->body['office_hours']);
    $exists=DB::val("SELECT COUNT(*) FROM ai_guidelines WHERE company_id=?",[companyId()]);
    $exists ? DB::update('ai_guidelines',$data,"company_id=?",[companyId()]) : DB::insert('ai_guidelines',array_merge($data,['company_id'=>companyId()]));
    Response::ok(null,'Diretrizes salvas.');
},$ADM);

// ═══════════════════════════════════════════════════════════
// USUÁRIOS
// ═══════════════════════════════════════════════════════════
$router->get('/api/users', function(Request $req){
    Response::ok(DB::rows("SELECT id,name,email,role,active,avatar_url,last_login_at FROM users WHERE company_id=? AND deleted_at IS NULL ORDER BY name",[companyId()]));
},$ADM);

$router->post('/api/users', function(Request $req){
    $v=new Validator(); if(!$v->check($req->body,['name'=>'required','email'=>'required|email','password'=>'required|min:6','role'=>'required'])) Response::error('Dados inválidos.',422,$v->errors());
    $exists=DB::val("SELECT COUNT(*) FROM users WHERE email=? AND company_id=? AND deleted_at IS NULL",[$req->get('email'),companyId()]);
    if($exists) Response::error('E-mail já cadastrado.',409);
    $id=DB::insert('users',['name'=>$req->get('name'),'email'=>$req->get('email'),'password_hash'=>password_hash($req->get('password'),PASSWORD_BCRYPT,['cost'=>12]),'role'=>$req->get('role')]);
    Response::ok(['id'=>$id],'Usuário criado.',201);
},$ADM);

$router->put('/api/users/{id}', function(Request $req){
    $data=array_intersect_key($req->body,array_flip(['name','role','active']));
    if(!empty($req->body['password'])) $data['password_hash']=password_hash($req->body['password'],PASSWORD_BCRYPT,['cost'=>12]);
    DB::update('users',$data,"id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Atualizado.');
},$ADM);

$router->delete('/api/users/{id}', function(Request $req){
    if((int)$_GET['id']===userId()) Response::error('Não pode remover a si mesmo.');
    DB::softDelete('users',"id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Removido.');
},$ADM);

// ═══════════════════════════════════════════════════════════
// TERMINAIS
// ═══════════════════════════════════════════════════════════
$router->get('/api/terminals', function(Request $req){
    Response::ok(DB::rows("SELECT id,name,phone_number,zapi_instance,status,daily_msg_count,daily_msg_date,last_status_at,active FROM terminals WHERE company_id=? AND active=1 ORDER BY name",[companyId()]));
},$ADM);

$router->post('/api/terminals', function(Request $req){
    $v=new Validator(); if(!$v->check($req->body,['name'=>'required','zapi_instance'=>'required','zapi_token'=>'required'])) Response::error('Dados inválidos.',422,$v->errors());
    $inst=trim($req->get('zapi_instance'));
    $exists=DB::val("SELECT COUNT(*) FROM terminals WHERE company_id=? AND zapi_instance=? AND active=1",[companyId(),$inst]);
    if($exists) Response::error('Instance ID já cadastrado.',409);
    $id=DB::insert('terminals',['name'=>trim($req->get('name')),'zapi_instance'=>$inst,'zapi_token'=>trim($req->get('zapi_token')),'zapi_client_token'=>trim($req->get('zapi_client_token',''))?:null,'phone_number'=>preg_replace('/\D/','',$req->get('phone_number',''))?:null,'status'=>'waiting']);
    // Configura webhook automaticamente
    $t=DB::row("SELECT * FROM terminals WHERE id=?",[$id]);
    $wh=(env('APP_URL','https://'.$_SERVER['HTTP_HOST'])).'/webhook?i='.$inst;
    try{ (new ZapiService($t))->setWebhook($wh); }catch(Throwable){}
    // Verifica status inicial
    try{ $st=(new ZapiService($t))->status(); $connected=($st['connected']??false)||($st['status']??'')==='CONNECTED'; if($connected) DB::run("UPDATE terminals SET status='connected' WHERE id=?",[$id]); }catch(Throwable){}
    Response::ok(['id'=>$id,'webhook_url'=>$wh],'Terminal criado.',201);
},$ADM);

$router->put('/api/terminals/{id}', function(Request $req){
    $id=(int)$_GET['id'];
    $data=[];
    if($req->get('name'))              $data['name']=trim($req->get('name'));
    if($req->get('phone_number')!==null) $data['phone_number']=preg_replace('/\D/','',$req->get('phone_number'))?:null;
    if($req->get('zapi_token'))        $data['zapi_token']=trim($req->get('zapi_token'));
    if($req->get('zapi_client_token')) $data['zapi_client_token']=trim($req->get('zapi_client_token'));
    if(!$data) Response::error('Nada para atualizar.');
    DB::update('terminals',$data,"id=? AND company_id=?",[$id,companyId()]);
    Response::ok(null,'Atualizado.');
},$ADM);

$router->delete('/api/terminals/{id}', function(Request $req){
    $id=(int)$_GET['id']; $cid=companyId();
    $open=DB::val("SELECT COUNT(*) FROM conversations WHERE terminal_id=? AND status!='closed'",[$id]);
    if($open) Response::error("Terminal tem $open conversa(s) aberta(s). Encerre antes de excluir.",409);
    $t=DB::row("SELECT * FROM terminals WHERE id=? AND company_id=?",[$id,$cid]);
    if($t) try{ (new ZapiService($t))->disconnect(); }catch(Throwable){}
    DB::run("UPDATE terminals SET active=0 WHERE id=? AND company_id=?",[$id,$cid]);
    Response::ok(null,'Terminal removido.');
},$ADM);

$router->get('/api/terminals/{id}/status', function(Request $req){
    $id=(int)$_GET['id'];
    $t=DB::row("SELECT * FROM terminals WHERE id=? AND company_id=? AND active=1",[$id,companyId()]);
    if(!$t) Response::notFound();
    $r=(new ZapiService($t))->status();
    $connected=($r['connected']??false)===true||($r['status']??'')==='CONNECTED'||($r['status']??'')==='connected';
    $status=$connected?'connected':'disconnected';
    $phone=$r['phone']??$r['number']??$r['me']['phone']??$t['phone_number']??null;
    DB::run("UPDATE terminals SET status=?,phone_number=COALESCE(?,phone_number),last_status_at=NOW() WHERE id=?",[$status,$phone??null,$id]);
    Response::ok(['status'=>$status,'phone'=>$phone,'raw'=>$r]);
},$ADM);

$router->get('/api/terminals/{id}/qrcode', function(Request $req){
    $t=DB::row("SELECT * FROM terminals WHERE id=? AND company_id=? AND active=1",[(int)$_GET['id'],companyId()]);
    if(!$t) Response::notFound();
    DB::run("UPDATE terminals SET status='waiting' WHERE id=?",[$t['id']]);
    Response::ok((new ZapiService($t))->qrcode());
},$ADM);

$router->post('/api/terminals/{id}/setup-webhook', function(Request $req){
    $t=DB::row("SELECT * FROM terminals WHERE id=? AND company_id=? AND active=1",[(int)$_GET['id'],companyId()]);
    if(!$t) Response::notFound();
    $url=(env('APP_URL','https://'.$_SERVER['HTTP_HOST'])).'/webhook?i='.$t['zapi_instance'];
    $r=(new ZapiService($t))->setWebhook($url);
    Response::ok(['webhook_url'=>$url,'result'=>$r],'Webhook configurado.');
},$ADM);

// ═══════════════════════════════════════════════════════════
// NOTIFICAÇÕES
// ═══════════════════════════════════════════════════════════
$router->get('/api/notifications', function(Request $req){
    $rows=DB::rows("SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 50",[userId()]);
    Response::ok($rows);
},$A);

$router->post('/api/notifications/read-all', function(Request $req){
    DB::run("UPDATE notifications SET read_at=NOW() WHERE user_id=? AND read_at IS NULL",[userId()]);
    Response::ok(null,'Marcadas como lidas.');
},$A);

$router->post('/api/notifications/{id}/read', function(Request $req){
    DB::run("UPDATE notifications SET read_at=NOW() WHERE id=? AND user_id=?",[(int)$_GET['id'],userId()]);
    Response::ok(null,'Lida.');
},$A);

// ═══════════════════════════════════════════════════════════
// RESPOSTAS RÁPIDAS
// ═══════════════════════════════════════════════════════════
$router->get('/api/quick-replies', function(Request $req){
    Response::ok(DB::rows("SELECT * FROM quick_replies WHERE company_id=? AND active=1 ORDER BY shortcut",[companyId()]));
},$A);

$router->post('/api/quick-replies', function(Request $req){
    $v=new Validator(); if(!$v->check($req->body,['shortcut'=>'required','title'=>'required','content'=>'required'])) Response::error('Dados inválidos.',422,$v->errors());
    $id=DB::insert('quick_replies',$req->only(['shortcut','title','content','type','media_url']));
    Response::ok(['id'=>$id],'Criada.',201);
},$A);

$router->delete('/api/quick-replies/{id}', function(Request $req){
    DB::run("UPDATE quick_replies SET active=0 WHERE id=? AND company_id=?",[(int)$_GET['id'],companyId()]);
    Response::ok(null,'Removida.');
},$A);

// ═══════════════════════════════════════════════════════════
// DISPATCH
// ═══════════════════════════════════════════════════════════
$router->dispatch($req);

// ── UPLOAD DE MÍDIA PARA BROADCAST ────────────────────────────────────────────
$router->post('/api/media/upload', function(Request $req) {
    // Recebe arquivo via multipart ou base64 via JSON
    if (!empty($_FILES['file'])) {
        $file = $_FILES['file'];
        if ($file['error'] !== UPLOAD_ERR_OK) Response::error('Erro no upload: '.$file['error'], 400);
        
        $maxSize = 16 * 1024 * 1024; // 16MB
        if ($file['size'] > $maxSize) Response::error('Arquivo muito grande (máx 16MB)', 400);
        
        $data = file_get_contents($file['tmp_name']);
        $mime = $file['type'] ?: mime_content_type($file['tmp_name']);
        $name = $file['name'];
        $b64  = base64_encode($data);
        
        // Detecta tipo para Z-API
        $type = 'document';
        if (str_starts_with($mime, 'image/'))  $type = 'image';
        elseif (str_starts_with($mime, 'video/')) $type = 'video';
        elseif (str_starts_with($mime, 'audio/')) $type = 'audio';
        
        Response::ok([
            'type'      => $type,
            'mime'      => $mime,
            'name'      => $name,
            'size'      => $file['size'],
            'base64'    => "data:{$mime};base64,{$b64}",
            'b64_raw'   => $b64,
        ], 'Upload OK');
    } else {
        Response::error('Nenhum arquivo enviado', 400);
    }
}, $A);

