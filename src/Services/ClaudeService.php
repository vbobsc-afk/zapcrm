<?php
/**
 * ZapCRM - ClaudeService.php
 * Integração com Claude AI (Anthropic)
 * A IA segue rigorosamente as diretrizes cadastradas para cada empresa.
 */
class ClaudeService {
    private string $key;
    private string $model;

    public function __construct() {
        $this->key   = env('CLAUDE_API_KEY','');
        $this->model = env('CLAUDE_MODEL','claude-sonnet-4-20250514');
    }

    /**
     * Detecta intenção e sentimento da mensagem do cliente.
     * Retorna array com: intent, sentiment, score, transfer, summary
     */
    public function detectIntent(string $message): array {
        $prompt = 'Analise esta mensagem e retorne APENAS JSON válido (sem markdown):
{"intent":"purchase|complaint|support|info|cancel|angry|neutral|other",
 "sentiment":"positive|negative|neutral",
 "score":<-1.0 a 1.0>,
 "transfer":true/false,
 "summary":"frase curta"}
transfer=true se o cliente estiver muito bravo ou com reclamação grave.
Mensagem: "'.addslashes($message).'"';
        $r = $this->call([['role'=>'user','content'=>$prompt]], 300, 0.1);
        return $this->parseJson($r) ?? ['intent'=>'neutral','sentiment'=>'neutral','score'=>0,'transfer'=>false,'summary'=>''];
    }

    /**
     * Extrai termos de produtos buscados na mensagem.
     */
    public function extractProducts(string $message): array {
        $r = $this->call([['role'=>'user','content'=>
            'Extraia produtos ou categorias buscados. JSON: {"terms":["t1","t2"]}. Se nenhum: {"terms":[]}.'.
            "\nMensagem: \"".addslashes($message).'"'
        ]], 150, 0.1);
        return $this->parseJson($r)['terms'] ?? [];
    }

    /**
     * Extrai número/nome de pedido mencionado.
     */
    public function extractOrder(string $message): ?string {
        $r = $this->call([['role'=>'user','content'=>
            'Extraia número de pedido, rastreio ou nome de cliente. JSON: {"query":"valor"} ou {"query":null}.'.
            "\nMensagem: \"".addslashes($message).'"'
        ]], 100, 0.1);
        return $this->parseJson($r)['query'] ?? null;
    }

    /**
     * Transcreve áudio base64 para texto.
     */
    public function transcribe(string $base64, string $mime='audio/ogg'): string {
        $body = ['model'=>$this->model,'max_tokens'=>500,'messages'=>[[
            'role'=>'user','content'=>[
                ['type'=>'text','text'=>'Transcreva este áudio em português do Brasil. Retorne apenas a transcrição.'],
                ['type'=>'document','source'=>['type'=>'base64','media_type'=>$mime,'data'=>$base64]],
            ]
        ]]];
        return $this->rawCall($body);
    }

    /**
     * Gera resposta ao cliente seguindo RIGOROSAMENTE as diretrizes da empresa.
     * $guidelines = array da tabela ai_guidelines
     */
    public function reply(array $guidelines, array $history, string $message,
                          array $products=[], array $orders=[], string $transcript=''): string
    {
        // System prompt com diretrizes da empresa — obrigatórias
        $system = $guidelines['system_prompt'] ?? '';
        if (!$system) return 'Olá! Como posso ajudar?';

        // Contexto de estoque
        if ($products) {
            $system .= "\n\n=== ESTOQUE DISPONÍVEL ===\n";
            foreach ($products as $p) {
                $s = (int)$p['stock']>0 ? "✅ EM ESTOQUE ({$p['stock']} {$p['unit']})" : "❌ SEM ESTOQUE";
                $pr = $p['price'] ? 'R$ '.number_format($p['price'],2,',','.') : 'consultar';
                $system .= "• {$p['name']} | $s | $pr\n";
            }
        }

        // Contexto de pedidos
        if ($orders) {
            $system .= "\n\n=== PEDIDOS DO CLIENTE ===\n";
            foreach ($orders as $o) {
                $system .= "• Pedido #{$o['order_number']} — ".self::orderLabel($o['status']);
                if ($o['tracking_code']) $system .= " | Rastreio: {$o['tracking_code']}";
                if ($o['estimated_delivery']) $system .= " | Previsão: ".date('d/m/Y',strtotime($o['estimated_delivery']));
                $system .= "\n";
            }
        }

        // Tom de voz
        $tons = ['formal'=>'formal e profissional','semiformal'=>'semiformal e cordial','casual'=>'casual e amigável'];
        $system .= "\nTom de voz: ".($tons[$guidelines['voice_tone']??'semiformal']??'semiformal');
        $system .= "\nResposta máxima: ".($guidelines['max_tokens']??500)." tokens.";
        $system .= "\nIMPORTANTE: Siga RIGOROSAMENTE as diretrizes acima em TODAS as respostas.";

        // Histórico (últimas 12 trocas)
        $messages = [];
        foreach (array_slice($history,-12) as $m) {
            $role = $m['origin']==='contact' ? 'user' : 'assistant';
            $txt  = $m['content_text'] ?? (is_string($m['content']) ? $m['content'] : '');
            if ($txt) $messages[] = ['role'=>$role,'content'=>$txt];
        }

        $final = $message;
        if ($transcript) $final .= "\n[Áudio: $transcript]";
        $messages[] = ['role'=>'user','content'=>$final];

        return $this->call($messages, (int)($guidelines['max_tokens']??500), (float)($guidelines['temperature']??0.7), $system);
    }

    private static function orderLabel(string $s): string {
        return match($s) {
            'pending'=>'⏳ Pendente','confirmed'=>'✅ Confirmado','processing'=>'🔧 Processando',
            'shipped'=>'📦 Enviado','out_for_delivery'=>'🚚 Saiu p/ entrega',
            'delivered'=>'✅ Entregue','returned'=>'↩️ Devolvido','cancelled'=>'❌ Cancelado',
            default=>$s
        };
    }

    private function call(array $messages, int $max, float $temp, string $system=''): string {
        $body = ['model'=>$this->model,'max_tokens'=>$max,'temperature'=>$temp,'messages'=>$messages];
        if ($system) $body['system'] = $system;
        return $this->rawCall($body);
    }

    private function rawCall(array $body): string {
        if (!$this->key) return 'IA não configurada.';
        $ch = curl_init('https://api.anthropic.com/v1/messages');
        curl_setopt_array($ch,[
            CURLOPT_RETURNTRANSFER=>true, CURLOPT_POST=>true,
            CURLOPT_POSTFIELDS=>json_encode($body),
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','x-api-key: '.$this->key,'anthropic-version: 2023-06-01'],
            CURLOPT_TIMEOUT=>60,
        ]);
        $resp = curl_exec($ch); $err = curl_error($ch); curl_close($ch);
        if ($err) return 'Erro de comunicação com IA.';
        $data = json_decode($resp,true);
        return $data['content'][0]['text'] ?? 'Sem resposta da IA.';
    }

    private function parseJson(string $text): ?array {
        $text = preg_replace('/```(?:json)?|```/','',$text);
        if (preg_match('/\{.*\}/s',$text,$m)) return json_decode($m[0],true);
        return null;
    }
}
