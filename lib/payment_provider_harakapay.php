<?php
declare(strict_types=1);
require_once __DIR__ . '/payment_provider.php';

final class BwHarakaPayProvider implements BwPaymentProvider {
    private array $cfg;
    public function __construct(array $cfg) { $this->cfg = $cfg; }
    public function name(): string { return 'harakapay'; }
    public function currency(): string { return 'TZS'; }

    private function base(): string { return rtrim((string)($this->cfg['base_url'] ?? 'https://harakapay.net'), '/'); }
    private function apiKey(): string { return (string)($this->cfg['api_key'] ?? ''); }
    private function webhookSecret(): string { return (string)($this->cfg['webhook_secret'] ?? ''); }

    public function initiate(array $order): array {
        $phone = $this->normalizePhone((string)($order['phone'] ?? ''));
        $amount = (int)($order['amount'] ?? 0); // TZS whole units
        $ref = (string)($order['reference'] ?? '');
        $desc = (string)($order['description'] ?? 'MT-API Internet');
        $callback = (string)($order['callbackUrl'] ?? '');

        if (($this->cfg['sandbox'] ?? false) && $this->apiKey() === '') {
            return ['success'=>true,'provider'=>'harakapay','status'=>'pending','message'=>'[SANDBOX] HarakaPay STK push simulated. Confirm via sandbox webhook.','providerRef'=>'SIM-HKP-' . $ref,'checkoutId'=>'SIM-HKP-' . $ref];
        }
        if ($this->apiKey() === '') return ['success'=>false,'code'=>'harakapay_not_configured','message'=>'HarakaPay API key is not configured.'];

        $payload = [
            'order_id' => $ref,
            'phone' => $phone,
            'amount' => $amount,
            'description' => $desc,
            'webhook_url' => $callback,
        ];
        $res = bw_http_json('POST', $this->base() . '/api/v1/collect', [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'X-API-Key' => $this->apiKey(),
        ], $payload);
        $json = json_decode($res['body'], true);
        $ok = $res['status'] >= 200 && $res['status'] < 300 && is_array($json) && (($json['status'] ?? '') === 'success' || ($json['success'] ?? false) === true);
        $data = is_array($json['data'] ?? null) ? $json['data'] : (is_array($json) ? $json : []);
        $providerRef = (string)($data['order_id'] ?? $data['transid'] ?? $data['reference'] ?? $ref);
        $msg = (string)($data['message'] ?? $json['message'] ?? ($ok ? 'STK push sent.' : 'HarakaPay request failed.'));
        if (!$ok && is_array($json)) $msg = (string)($json['message'] ?? $msg);
        return ['success'=>$ok,'provider'=>'harakapay','status'=>'pending','message'=>$msg,'providerRef'=>$providerRef,'checkoutId'=>$providerRef,'httpStatus'=>$res['status'],'raw'=>$json];
    }

    public function status(string $reference): array {
        if (($this->cfg['sandbox'] ?? false) && $this->apiKey() === '') return ['success'=>true,'provider'=>'harakapay','status'=>'pending','message'=>'[SANDBOX] pending'];
        if ($this->apiKey() === '') return ['success'=>false,'code'=>'harakapay_not_configured','message'=>'HarakaPay API key is not configured.'];
        $res = bw_http_json('GET', $this->base() . '/api/v1/status/' . rawurlencode($reference), [
            'Accept' => 'application/json',
            'X-API-Key' => $this->apiKey(),
        ], null);
        $json = json_decode($res['body'], true);
        $data = is_array($json['data'] ?? null) ? $json['data'] : (is_array($json) ? $json : []);
        $status = bw_payment_normalise_status((string)($data['status'] ?? $json['status'] ?? 'pending'));
        return ['success'=>$res['status']>=200 && $res['status']<300,'provider'=>'harakapay','status'=>$status,'providerRef'=>(string)($data['order_id'] ?? $reference),'amount'=>(int)($data['amount'] ?? 0),'raw'=>$json];
    }

    public function verifyWebhook(string $rawBody, array $headers, ?string $secret = null): ?array {
        $secret = $secret ?: $this->webhookSecret();
        $json = json_decode($rawBody, true);
        if (!is_array($json)) return null;
        // HarakaPay may send token in query or header; also accept HMAC if configured.
        $token = bw_payment_header($headers, 'x-webhook-token');
        $sig = bw_payment_header($headers, 'x-harakapay-signature');
        $ok = false;
        if ($secret !== '') {
            if ($token !== '' && hash_equals($secret, $token)) $ok = true;
            if (!$ok && $sig !== '') {
                $calc = hash_hmac('sha256', $rawBody, $secret);
                if (hash_equals($calc, $sig)) $ok = true;
            }
            // Allow sandbox when no real secret configured by admin yet? no - require secret.
        } else {
            // sandbox mode with no secret: accept only if explicitly marked sandbox via header
            $sandbox = ($this->cfg['sandbox'] ?? false);
            $sandboxHeader = bw_payment_header($headers, 'x-mtapi-sandbox');
            if ($sandbox && $sandboxHeader === '1') $ok = true;
        }
        if (!$ok) return null;
        $status = bw_payment_normalise_status((string)($json['status'] ?? $json['payment_status'] ?? 'pending'));
        $ref = (string)($json['order_id'] ?? $json['reference'] ?? $json['transid'] ?? '');
        return [
            'provider' => 'harakapay',
            'event' => (string)($json['event'] ?? 'payment'),
            'reference' => $ref,
            'providerRef' => (string)($json['transid'] ?? $json['order_id'] ?? $ref),
            'status' => $status,
            'amount' => (int)($json['amount'] ?? 0),
            'currency' => 'TZS',
            'raw' => $json,
        ];
    }

    private function normalizePhone(string $phone): string {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strncmp($digits, '255', 3) === 0) $digits = '0' . substr($digits, 3);
        if (strlen($digits) === 9) $digits = '0' . $digits;
        return $digits; // HarakaPay expects local 0XXXXXXXXX
    }
}