<?php
// Testa a rota exata que o frontend chama
$token = 'ZAP_MASTER_NOLOGIN';
$host  = $_SERVER['HTTP_HOST'];

// Testa /api/conversations
$ch = curl_init("https://$host/zap_backend.php/api/conversations?status=open&_token=$token");
curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_SSL_VERIFYPEER=>false]);
$r1 = json_decode(curl_exec($ch),true);
$c1 = curl_getinfo($ch,CURLINFO_HTTP_CODE);
curl_close($ch);

// Testa /api/conversations/1/messages
$ch2 = curl_init("https://$host/zap_backend.php/api/conversations/1/messages?_token=$token");
curl_setopt_array($ch2,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_SSL_VERIFYPEER=>false]);
$raw2 = curl_exec($ch2);
$r2 = json_decode($raw2,true);
$c2 = curl_getinfo($ch2,CURLINFO_HTTP_CODE);
curl_close($ch2);

// Testa /api/conversations/1 (sem messages)
$ch3 = curl_init("https://$host/zap_backend.php/api/conversations/1?_token=$token");
curl_setopt_array($ch3,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_SSL_VERIFYPEER=>false]);
$r3 = json_decode(curl_exec($ch3),true);
$c3 = curl_getinfo($ch3,CURLINFO_HTTP_CODE);
curl_close($ch3);

header('Content-Type: application/json');
echo json_encode([
    'conversations_list' => ['http'=>$c1,'success'=>$r1['success']??false,'count'=>count($r1['data']??[])],
    'conversation_1'     => ['http'=>$c3,'success'=>$r3['success']??false,'data'=>$r3['data']??$r3],
    'messages_conv_1'    => ['http'=>$c2,'success'=>$r2['success']??false,'total'=>$r2['total']??0,'count'=>count($r2['data']??[]),'raw'=>substr($raw2,0,300)],
],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);
