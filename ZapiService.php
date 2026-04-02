<?php
/**
 * ZapCRM - ZapiService.php
 * Integração completa com Z-API WhatsApp
 */
class ZapiService {
    private string $base;
    private string $clientToken;

    public function __construct(array $terminal) {
        $base = env('ZAPI_BASE_URL', 'https://api.z-api.io/instances');
        $this->base        = "$base/{$terminal['zapi_instance']}/token/{$terminal['zapi_token']}";
        $this->clientToken = $terminal['zapi_client_token'] ?? '';
    }

    public function status(): array              { return $this->get('/status'); }
    public function qrcode(): array              { return $this->get('/qr-code/image'); }
    public function disconnect(): array          { return $this->post('/disconnect', []); }

    public function sendText(string $phone, string $msg): array {
        return $this->post('/send-text', ['phone'=>$phone,'message'=>$msg]);
    }
    public function sendImage(string $phone, string $url, string $caption=''): array {
        return $this->post('/send-image', ['phone'=>$phone,'image'=>$url,'caption'=>$caption]);
    }
    public function sendAudio(string $phone, string $url): array {
        return $this->post('/send-audio', ['phone'=>$phone,'audio'=>$url]);
    }
    public function sendVideo(string $phone, string $url, string $caption=''): array {
        return $this->post('/send-video', ['phone'=>$phone,'video'=>$url,'caption'=>$caption]);
    }
    public function sendDocument(string $phone, string $url, string $filename): array {
        return $this->post('/send-document/pdf', ['phone'=>$phone,'document'=>$url,'fileName'=>$filename]);
    }
    public function sendByType(string $phone, string $type, string $content, string $mediaUrl='', string $caption='', string $filename=''): array {
        $r = match($type) {
            'image'    => $this->sendImage($phone, $mediaUrl, $caption),
            'audio'    => $this->sendAudio($phone, $mediaUrl),
            'video'    => $this->sendVideo($phone, $mediaUrl, $caption),
            'document' => $this->sendDocument($phone, $mediaUrl, $filename ?: 'documento.pdf'),
            default    => $this->sendText($phone, $content),
        };
        // Se há texto adicional (message_content) além da legenda para imagem/vídeo, envia como mensagem de texto separada
        if (in_array($type, ['image','video']) && !empty(trim($content))) {
            usleep(800000); // 0.8s de pausa para não spammar
            $this->sendText($phone, $content);
        }
        return $r;
    }
    public function setWebhook(string $url): array {
        return $this->post('/update-webhook-received', ['webhookReceived' => $url]);
    }
    public function markRead(string $phone, string $msgId): array {
        return $this->post('/read-message', ['phone'=>$phone,'messageId'=>$msgId]);
    }

    public function post(string $ep, array $data): array { return $this->req('POST',$ep,$data); }
    public function get(string $ep): array               { return $this->req('GET',$ep); }

    private function req(string $method, string $ep, array $data=[]): array {
        $ch = curl_init($this->base.$ep);
        curl_setopt_array($ch,[
            CURLOPT_RETURNTRANSFER=>true, CURLOPT_CUSTOMREQUEST=>$method,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Client-Token: '.$this->clientToken],
            CURLOPT_TIMEOUT=>20, CURLOPT_SSL_VERIFYPEER=>false,
        ]);
        if ($method==='POST') curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($err) return ['error'=>$err,'_code'=>0];
        $r = json_decode($resp, true) ?? ['_raw'=>$resp];
        $r['_code'] = $code;
        return $r;
    }
}
