<?php
declare(strict_types=1);
require_once __DIR__ . '/payment_provider.php';

final class BwPaystackProvider implements BwPaymentProvider {
    private array $cfg;
    public function __construct(array $cfg) { $this->cfg = $cfg; }
    public function name(): string { return 'paystack'; }
    public function currency(): string { return strtoupper((string)($this->cfg['currency'] ?? 'KES')); }

    private function base(): string { return rtrim((string)($this->cfg['base_url'] ?? 'https://api.paystack.co'), '/'); }
    private function secret(): string { return (string)($this->cfg['secret_key'] ?? ''); }

    public function initiate(array $order): array {
        $secret = $this->secret();
        $amount = (int)($order['amount'] ?? 0); // cents
        $phone = $this->normalizePhone((string)($order['phone'] ?? ''));
        $email = trim((string)($order['email'] ?? ''));
        if ($email === '') $email = 'customer+' . preg_replace('/\D+/','',$phone) . '@mtapi.local';
        $ref = (string)($order['reference'] ?? '');
        $callback = (string)($order['callbackUrl'] ?? '');

        if (($this->cfg['sandbox'] ?? false) && $secret === '') {
            // sandbox stub: simulate pending STK push
            return ['success'=>true,'provider'=>'paystack','status'=>'pending','message'=>'[SANDBOX] Paystack STK push simulated. Use sandbox callback to confirm.','providerRef'=>'SIM-PSK-' . $ref,'checkoutId'=>'SIM-PSK-' . $ref];
        }
        if ($secret === '') return ['success'=>false,'code'=>'paystack_not_configured','message'=>'Paystack secret key is not configured.'];

        $payload = [
            'amount' => $amount,
            'email' => $email,
            'currency' => $this->currency(),
            'reference' => $ref,
            'mobile_money' => ['phone' => $phone, 'provider' => 'mpesa'],
        ];
        if ($callback !== '') $payload['callback_url'] = $callback;
        $res = bw_http_json('POST', $this->base() . '/charge', [
            'Authorization' => 'Bearer ' . $secret,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ], $payload);
        $json = json_decode($res['body'], true);
        if ($res['status'] < 200 || $res['status'] >= 300 || !is_array($json)) {
            $msg = is_array($json) ? (string)($json['message'] ?? 'Paystack request failed') : 'Paystack request failed';
            return ['success'=>false,'code'=>'paystack_http_error','message'=>$msg,'httpStatus'=>$res['status'],'raw'=>$json];
        }
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $status = bw_payment_normalise_status((string)($data['status'] ?? ($json['status'] ? 'pending' : 'failed')));
        $providerRef = (string)($data['reference'] ?? $ref);
        return [
            'success' => ($json['status'] ?? false) === true,
            'provider' => 'paystack',
            'status' => $status,
            'message' => (string)($data['display_text'] ?? $data['gateway_response'] ?? $json['message'] ?? 'Paystack charge initiated.'),
            'providerRef' => $providerRef,
            'checkoutId' => $providerRef,
            'raw' => $json,
        ];
    }

    public function status(string $reference): array {
        $secret = $this->secret();
        if (($this->cfg['sandbox'] ?? false) && $secret === '') return ['success'=>true,'provider'=>'paystack','status'=>'pending','message'=>'[SANDBOX] pending'];
        if ($secret === '') return ['success'=>false,'code'=>'paystack_not_configured','message'=>'Paystack secret key is not configured.'];
        $res = bw_http_json('GET', $this->base() . '/transaction/verify/' . rawurlencode($reference), [
            'Authorization' => 'Bearer ' . $secret,
            'Accept' => 'application/json',
        ], null);
        $json = json_decode($res['body'], true);
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $status = bw_payment_normalise_status((string)($data['status'] ?? 'pending'));
        $paid = $status === 'paid' || ((string)($data['gateway_response'] ?? '') === 'Successful');
        return ['success'=>($res['status']>=200 && $res['status']<300),'provider'=>'paystack','status'=>$paid?'paid':$status,'providerRef'=>(string)($data['reference'] ?? $reference),'amount'=>(int)($data['amount'] ?? 0),'raw'=>$json];
    }

    public function verifyWebhook(string $rawBody, array $headers, ?string $secret = null): ?array {
        $secret = $secret ?: $this->secret();
        $sig = bw_payment_header($headers, 'x-paystack-signature');
        if ($secret === '' || $sig === '') return null;
        $computed = hash_hmac('sha512', $rawBody, $secret);
        if (!hash_equals($computed, $sig)) return null;
        $json = json_decode($rawBody, true);
        if (!is_array($json)) return null;
        $event = (string)($json['event'] ?? '');
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $status = bw_payment_normalise_status((string)($data['status'] ?? ($event === 'charge.success' ? 'success' : 'pending')));
        if ($event === 'charge.success') $status = 'paid';
        return [
            'provider' => 'paystack',
            'event' => $event,
            'reference' => (string)($data['reference'] ?? ''),
            'providerRef' => (string)($data['reference'] ?? ''),
            'status' => $status,
            'amount' => (int)($data['amount'] ?? 0),
            'currency' => strtoupper((string)($data['currency'] ?? $this->currency())),
            'raw' => $json,
        ];
    }

    private function normalizePhone(string $phone): string {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) === 10 && strncmp($digits, '0', 1) === 0) return '254' . substr($digits, 1);
        if (strlen($digits) === 9) return '254' . $digits;
        return $digits;
    }
}