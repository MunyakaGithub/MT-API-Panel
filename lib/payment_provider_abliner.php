<?php
declare(strict_types=1);
require_once __DIR__ . '/payment_provider.php';

final class BwAblinerProvider implements BwPaymentProvider {
    private array $cfg;
    public function __construct(array $cfg) { $this->cfg = $cfg; }
    public function name(): string { return 'abliner'; }
    public function currency(): string { return 'TZS'; }

    private function base(): string { return rtrim((string)($this->cfg['base_url'] ?? 'https://abliner.net/api/v1'), '/'); }
    private function apiKey(): string { return (string)($this->cfg['api_key'] ?? ''); }
    private function webhookSecret(): string { return (string)($this->cfg['webhook_secret'] ?? ''); }

    public function initiate(array $order): array {
        $phone = $this->normalizePhone((string)($order['phone'] ?? ''));
        $amount = (int)($order['amount'] ?? 0);
        $ref = (string)($order['reference'] ?? '');
        $desc = (string)($order['description'] ?? 'MT-API Internet');
        $callback = (string)($order['callbackUrl'] ?? '');

        if (($this->cfg['sandbox'] ?? false) && $this->apiKey() === '') {
            return ['success'=>true,'provider'=>'abliner','status'=>'pending','message'=>'[SANDBOX] Abliner payment simulated. Confirm via sandbox webhook.','providerRef'=>'SIM-ABL-' . $ref,'checkoutId'=>'SIM-ABL-' . $ref];
        }
        if ($this->apiKey() === '') return ['success'=>false,'code'=>'abliner_not_configured','message'=>'Abliner API key is not configured.'];

        $payload = [
            'reference' => $ref,
            'phone' => $phone,
            'amount' => $amount,
            'currency' => 'TZS',
            'description' => $desc,
            'callback_url' => $callback,
        ];
        $res = bw_http_json('POST', $this->base() . '/payments/collect', [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $this->apiKey(),
            'X-API-Key' => $this->apiKey(),
        ], $payload);
        $json = json_decode($res['body'], true);
        $data = is_array($json['data'] ?? null) ? $json['data'] : (is_array($json) ? $json : []);
        $ok = $res['status'] >= 200 && $res['status'] < 300 && is_array($json) && (($json['success'] ?? false) === true || ($json['status'] ?? '') === 'success' || ($data['status'] ?? '') !== 'failed');
        $providerRef = (string)($data['id'] ?? $data['reference'] ?? $data['transaction_id'] ?? $ref);
        $msg = (string)($data['message'] ?? $json['message'] ?? ($ok ? 'Payment request sent.' : 'Abliner request failed.'));
        return ['success'=>$ok,'provider'=>'abliner','status'=>'pending','message'=>$msg,'providerRef'=>$providerRef,'checkoutId'=>$providerRef,'httpStatus'=>$res['status'],'raw'=>$json];
    }

    public function status(string $reference): array {
        if (($this->cfg['sandbox'] ?? false) && $this->apiKey() === '') return ['success'=>true,'provider'=>'abliner','status'=>'pending','message'=>'[SANDBOX] pending'];
        if ($this->apiKey() === '') return ['success'=>false,'code'=>'abliner_not_configured','message'=>'Abliner API key is not configured.'];
        $res = bw_http_json('GET', $this->base() . '/payments/' . rawurlencode($reference), [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $this->apiKey(),
            'X-API-Key' => $this->apiKey(),
        ], null);
        $json = json_decode($res['body'], true);
        $data = is_array($json['data'] ?? null) ? $json['data'] : (is_array($json) ? $json : []);
        $status = bw_payment_normalise_status((string)($data['status'] ?? $json['status'] ?? 'pending'));
        return ['success'=>$res['status']>=200 && $res['status']<300,'provider'=>'abliner','status'=>$status,'providerRef'=>(string)($data['id'] ?? $reference),'amount'=>(int)($data['amount'] ?? 0),'raw'=>$json];
    }

    public function verifyWebhook(string $rawBody, array $headers, ?string $secret = null): ?array {
        $secret = $secret ?: $this->webhookSecret();
        $json = json_decode($rawBody, true);
        if (!is_array($json)) return null;
        $ok = false;
        if ($secret !== '') {
            $sig = bw_payment_header($headers, 'x-abliner-signature');
            $token = bw_payment_header($headers, 'x-webhook-token');
            if ($sig !== '') { $calc = hash_hmac('sha256', $rawBody, $secret); if (hash_equals($calc, $sig)) $ok = true; }
            if (!$ok && $token !== '' && hash_equals($secret, $token)) $ok = true;
        } else {
            $sandbox = ($this->cfg['sandbox'] ?? false);
            if ($sandbox && bw_payment_header($headers, 'x-mtapi-sandbox') === '1') $ok = true;
        }
        if (!$ok) return null;
        $status = bw_payment_normalise_status((string)($json['status'] ?? $json['payment_status'] ?? 'pending'));
        $ref = (string)($json['reference'] ?? $json['order_id'] ?? $json['transaction_id'] ?? '');
        return [
            'provider' => 'abliner',
            'event' => (string)($json['event'] ?? 'payment'),
            'reference' => $ref,
            'providerRef' => (string)($json['transaction_id'] ?? $json['id'] ?? $ref),
            'status' => $status,
            'amount' => (int)($json['amount'] ?? 0),
            'currency' => 'TZS',
            'raw' => $json,
        ];
    }

    private function normalizePhone(string $phone): string {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strncmp($digits, '0', 1) === 0) $digits = '255' . substr($digits, 1);
        if (strlen($digits) === 9) $digits = '255' . $digits;
        return $digits; // Abliner expects 255XXXXXXXXX
    }
}