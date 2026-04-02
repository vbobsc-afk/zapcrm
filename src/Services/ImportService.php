<?php
/**
 * ZapCRM - ImportService.php
 * Importação de Excel (.xlsx) e CSV para produtos, pedidos e contatos.
 */
class ImportService {

    /** Importa produtos */
    public static function products(int $companyId, string $file): array {
        $rows = self::read($file);
        if (!$rows) return ['imported'=>0,'errors'=>['Arquivo vazio ou inválido.']];
        $headers = array_shift($rows);
        $m = self::mapCols($headers,[
            'sku'        =>['sku','codigo','cod','ref','código'],
            'name'       =>['nome','produto','name','item','description','descrição'],
            'category'   =>['categoria','category','grupo','tipo'],
            'brand'      =>['marca','brand','fabricante'],
            'model'      =>['modelo','model'],
            'price'      =>['preco','preço','price','valor'],
            'cost_price' =>['custo','cost','custo_price'],
            'stock'      =>['estoque','stock','qtd','qty','quantidade'],
            'unit'       =>['unidade','unit','un'],
            'min_stock'  =>['estoque_min','min_stock'],
            'description'=>['descricao_longa','obs','observacao','detail'],
            'images'     =>['imagens','images','fotos','foto','image_url','img_url'],
            'weight'     =>['peso','weight'],
            'dimensions' =>['dimensoes','dimensions','medidas'],
        ]);
        $imported=0; $errors=[];
        DB::begin();
        try {
            DB::run("DELETE FROM products WHERE company_id=? AND source='excel'",[$companyId]);
            foreach ($rows as $i=>$row) {
                if (!array_filter($row)) continue;
                $line = $i+2;
                $name = self::val($row,$m['name']);
                if (!$name) { $errors[]="Linha $line: nome obrigatório"; continue; }
                $imgRaw = self::val($row,$m['images']);
                $images = $imgRaw ? json_encode(array_values(array_filter(array_map('trim',preg_split('/[|,;]/',$imgRaw))))) : '[]';
                try {
                    DB::upsert('products',[
                        'company_id'  =>$companyId,
                        'sku'         =>self::val($row,$m['sku']) ?? ('P'.str_pad($line,5,'0',STR_PAD_LEFT)),
                        'name'        =>mb_substr($name,0,300),
                        'description' =>self::val($row,$m['description']),
                        'category'    =>self::val($row,$m['category']),
                        'brand'       =>self::val($row,$m['brand']),
                        'model'       =>self::val($row,$m['model']),
                        'price'       =>self::money(self::val($row,$m['price'])),
                        'cost_price'  =>self::money(self::val($row,$m['cost_price'])),
                        'stock'       =>(int)(self::val($row,$m['stock'])??0),
                        'min_stock'   =>(int)(self::val($row,$m['min_stock'])??0),
                        'unit'        =>self::val($row,$m['unit'])??'un',
                        'weight'      =>self::val($row,$m['weight']),
                        'dimensions'  =>self::val($row,$m['dimensions']),
                        'images'      =>$images,
                        'source'      =>'excel',
                        'imported_at' =>date('Y-m-d H:i:s'),
                    ],['name','price','stock','images']);
                    $imported++;
                } catch(Throwable $e){ $errors[]="Linha $line: ".$e->getMessage(); }
            }
            DB::commit();
        } catch(Throwable $e){ DB::rollback(); throw $e; }
        return ['imported'=>$imported,'errors'=>$errors];
    }

    /** Importa pedidos/entregas */
    public static function orders(int $companyId, string $file): array {
        $rows = self::read($file);
        if (!$rows) return ['imported'=>0,'errors'=>['Arquivo vazio.']];
        $headers = array_shift($rows);
        $m = self::mapCols($headers,[
            'order_number'      =>['numero_pedido','pedido','order','order_number','num_pedido'],
            'customer_name'     =>['cliente','customer','nome','name'],
            'customer_phone'    =>['telefone','phone','celular','whatsapp','fone'],
            'customer_email'    =>['email','e-mail'],
            'status'            =>['status','situacao','situação'],
            'total_amount'      =>['valor','total','amount'],
            'shipping_address'  =>['endereco','address','endereço'],
            'tracking_code'     =>['rastreio','tracking','rastreamento'],
            'carrier'           =>['transportadora','carrier'],
            'estimated_delivery'=>['previsao','previsão','data_entrega','delivery_date'],
            'notes'             =>['obs','observacao','notes','nota'],
        ]);
        $statusMap=['pendente'=>'pending','aguardando'=>'pending','confirmado'=>'confirmed',
            'processando'=>'processing','enviado'=>'shipped','postado'=>'shipped',
            'saiu para entrega'=>'out_for_delivery','em rota'=>'out_for_delivery',
            'entregue'=>'delivered','devolvido'=>'returned','cancelado'=>'cancelled'];
        $imported=0; $errors=[];
        foreach ($rows as $i=>$row) {
            if (!array_filter($row)) continue;
            $line=$i+2;
            $num=self::val($row,$m['order_number']);
            if (!$num){$errors[]="Linha $line: número do pedido obrigatório";continue;}
            $rawStatus=strtolower(trim(self::val($row,$m['status'])??''));
            $status=$statusMap[$rawStatus]??'pending';
            $rawDate=self::val($row,$m['estimated_delivery']);
            $eta=null;
            if($rawDate){foreach(['d/m/Y','Y-m-d','d-m-Y','m/d/Y','d/m/y'] as $fmt){$d=\DateTime::createFromFormat($fmt,trim($rawDate));if($d){$eta=$d->format('Y-m-d');break;}}}
            try {
                DB::upsert('orders',[
                    'company_id'=>$companyId,'order_number'=>mb_substr($num,0,80),
                    'customer_name'=>self::val($row,$m['customer_name']),
                    'customer_phone'=>preg_replace('/\D/','',self::val($row,$m['customer_phone'])??'')?: null,
                    'customer_email'=>self::val($row,$m['customer_email']),
                    'status'=>$status,'total_amount'=>self::money(self::val($row,$m['total_amount'])),
                    'shipping_address'=>self::val($row,$m['shipping_address']),
                    'tracking_code'=>self::val($row,$m['tracking_code']),
                    'carrier'=>self::val($row,$m['carrier']),'estimated_delivery'=>$eta,
                    'notes'=>self::val($row,$m['notes']),'source'=>'excel','imported_at'=>date('Y-m-d H:i:s'),
                ],['status','tracking_code','estimated_delivery','customer_phone']);
                $imported++;
            } catch(Throwable $e){$errors[]="Linha $line: ".$e->getMessage();}
        }
        return ['imported'=>$imported,'errors'=>$errors];
    }

    /** Importa contatos para lista de transmissão */
    public static function broadcastContacts(int $broadcastId, int $companyId, string $file): array {
        $rows = self::read($file);
        if (!$rows) return ['imported'=>0,'errors'=>[]];
        $headers = array_shift($rows);
        $m = self::mapCols($headers,[
            'phone'=>['telefone','phone','celular','whatsapp','numero'],
            'name' =>['nome','name','cliente'],
            'email'=>['email','e-mail'],
        ]);
        $imported=0; $errors=[];
        foreach ($rows as $i=>$row) {
            if (!array_filter($row)) continue;
            $phone=preg_replace('/\D/','',self::val($row,$m['phone'])??'');
            if(strlen($phone)<10){$errors[]="Linha ".($i+2).": telefone inválido ($phone)";continue;}
            $contact=DB::row("SELECT id FROM contacts WHERE company_id=? AND phone=? LIMIT 1",[$companyId,$phone]);
            DB::insert('broadcast_contacts',[
                'broadcast_id'=>$broadcastId,'company_id'=>$companyId,
                'contact_id'=>$contact['id']??null,'phone'=>$phone,
                'name'=>self::val($row,$m['name'])??($contact['name']??null),'status'=>'pending',
            ]);
            $imported++;
        }
        DB::run("UPDATE broadcast_lists SET total_contacts=(SELECT COUNT(*) FROM broadcast_contacts WHERE broadcast_id=?) WHERE id=?",[$broadcastId,$broadcastId]);
        return ['imported'=>$imported,'errors'=>$errors];
    }

    // ── Internos ──────────────────────────────────────────────────────────
    private static function read(string $path): array {
        $ext=strtolower(pathinfo($path,PATHINFO_EXTENSION));
        if($ext==='xlsx' && class_exists('PhpOffice\PhpSpreadsheet\IOFactory')){
            $s=\PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();
            return $s->toArray(null,true,true,false);
        }
        return self::readCsv($path);
    }
    private static function readCsv(string $path): array {
        if(!file_exists($path))return[];
        $rows=[];$fh=fopen($path,'r');
        $first=fgets($fh);rewind($fh);
        $sep=substr_count($first,';')>=substr_count($first,',') ? ';' : ',';
        while(($r=fgetcsv($fh,0,$sep))!==false) $rows[]=$r;
        fclose($fh);return $rows;
    }
    private static function mapCols(array $headers, array $fields): array {
        $m=[];
        foreach($fields as $field=>$synonyms){
            $m[$field]=null;
            foreach($headers as $idx=>$h){
                if(in_array(mb_strtolower(trim((string)$h)),$synonyms)){$m[$field]=$idx;break;}
            }
        }
        return $m;
    }
    private static function val(array $row, ?int $idx): ?string {
        if($idx===null||!isset($row[$idx]))return null;
        $v=trim((string)$row[$idx]);return $v===''?null:$v;
    }
    private static function money(?string $v): ?float {
        if($v===null)return null;
        return(float)str_replace(['.',',' ],['','.'],preg_replace('/[^0-9,.]/','',$v));
    }
}
