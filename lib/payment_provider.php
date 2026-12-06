<?php
declare(strict_types=1);
/**
 * Payment provider contract (adapted from Bongowifi payment_provider.php).
 * Normalized states: pending|paid|failed|expired.
 */

interface BwPaymentProvider {
    public function name(): string;
    public function currency(): string;
    /** @param array{phone:string,amount:int,currency:string,reference:string,description:string,callbackUrl:string,email?:string} $order */
    public function initiate(array $order): array;
    public function status(string $reference): array;
    /** @return array|null normalized event or null when signature invalid */
    public function verifyWebhook(string $rawBody, array $headers, ?string $secret = null): ?array;
}

function bw_payment_normalise_status(string $status): string {
    $status = strtolower(trim($status));
    if (in_array($status, ['success','succeeded','paid','completed','complete','verified','settled','successful'], true)) return 'paid';
    if (in_array($status, ['expired','expire','timeout','timed_out','timedout'], true)) return 'expired';
    if (in_array($status, ['failed','failure','cancelled','canceled','rejected','declined','error'], true)) return 'failed';
    return 'pending';
}

function bw_payment_header(array $headers, string $name): string {
    $target = strtolower(str_replace('_', '-', $name));
    foreach ($headers as $key => $value) {
        $k = strtolower(str_replace('_', '-', (string)preg_replace('/^HTTP_/i', '', (string)$key)));
        if ($k === $target) return is_scalar($value) ? (string)$value : '';
    }
    return '';
}

function bw_payment_country_dial_code(string $currency): string {
    $c = strtoupper(trim($currency));
    if ($c === 'KES') return '254';
    if ($c === 'TZS') return '255';
    return '';
}

function bw_payment_normalise_phone_for_currency(string $phone, string $currency): string {
    $currency = strtoupper(trim($currency));
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if ($currency === 'KES') {
        if (strlen($digits) === 12 && preg_match('/^2547\d{8}$/', $digits)) return '0' . substr($digits, 3);
        if (strlen($digits) === 10 && preg_match('/^07\d{8}$/', $digits)) return $digits;
        if (strlen($digits) === 9 && preg_match('/^7\d{8}$/', $digits)) return '0' . $digits;
        if (strlen($digits) === 12 && preg_match('/^2541\d{8}$/', $digits)) return '0' . substr($digits, 3); // airtel KE
        if (strlen($digits) === 10 && preg_match('/^01\d{8}$/', $digits)) return $digits;
        return '';
    }
    if ($currency === 'TZS') {
        if (strlen($digits) === 12 && strncmp($digits, '255', 3) === 0) $digits = '0' . substr($digits, 3);
        if (strlen($digits) === 9) $digits = '0' . $digits;
        if (strlen($digits) === 10 && preg_match('/^0[67]\d{8}$/', $digits)) return $digits;
        return '';
    }
    return $digits;
}

function bw_http_json(string $method, string $url, array $headers, $body = null, int $timeout = 20): array {
    $payload = $body === null ? '' : (is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $h = [];
        foreach ($headers as $k => $v) $h[] = $k . ': ' . $v;
        $opts = [CURLOPT_RETURNTRANSFER=>true, CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_HTTPHEADER=>$h, CURLOPT_TIMEOUT=>$timeout, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_USERAGENT=>'MT-API/1.0'];
        if ($payload !== '' && $method !== 'GET') $opts[CURLOPT_POSTFIELDS] = $payload;
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = (string)curl_error($ch);
        curl_close($ch);
        return ['status'=>$status,'body'=>is_string($resp)?$resp:'','error'=>$err];
    }
    $hdr = '';
    foreach ($headers as $k => $v) $hdr .= $k . ': ' . $v . "\r\n";
    $ctx = stream_context_create(['http'=>['method'=>$method,'header'=>$hdr,'content'=>$payload,'ignore_errors'=>true,'timeout'=>$timeout],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
    $resp = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) { if (preg_match('/\s(\d{3})\s/', (string)$line, $m)) $status = (int)$m[1]; }
    return ['status'=>$status,'body'=>is_string($resp)?$resp:'','error'=>$resp===false?'stream_error':''];
}
function bw_payment_provider_label(string $provider): string {
    $map = ['paystack' => 'Paystack', 'harakapay' => 'HarakaPay', 'abliner' => 'Abliner'];
    return $map[strtolower($provider)] ?? ucfirst($provider);
}

function bw_payment_default_provider_for_currency(string $currency): string {
    $c = strtoupper(trim($currency));
    if ($c === 'KES') return 'paystack';
    // TZS default harakapay, but super admin can change
    $v = pay_setting('active_tz_provider', 'harakapay');
    return in_array($v, ['harakapay','abliner'], true) ? $v : 'harakapay';
}

function bw_payment_provider_for(string $provider, string $currency): ?BwPaymentProvider {
    $provider = strtolower(trim($provider));
    $currency = strtoupper(trim($currency));
    $sandbox = pay_setting('sandbox_mode', '1') === '1';
    if ($provider === 'paystack') {
        return new BwPaystackProvider([
            'secret_key' => (string)pay_setting('paystack_secret_key', ''),
            'public_key' => (string)pay_setting('paystack_public_key', ''),
            'currency' => $currency ?: 'KES',
            'base_url' => (string)pay_setting('paystack_base_url', 'https://api.paystack.co'),
            'sandbox' => $sandbox,
        ]);
    }
    if ($provider === 'harakapay') {
        return new BwHarakaPayProvider([
            'api_key' => (string)pay_setting('harakapay_api_key', ''),
            'base_url' => (string)pay_setting('harakapay_base_url', 'https://harakapay.net'),
            'webhook_secret' => (string)pay_setting('harakapay_webhook_secret', ''),
            'currency' => 'TZS',
            'sandbox' => $sandbox,
        ]);
    }
    if ($provider === 'abliner') {
        return new BwAblinerProvider([
            'api_key' => (string)pay_setting('abliner_api_key', ''),
            'webhook_secret' => (string)pay_setting('abliner_webhook_secret', ''),
            'base_url' => (string)pay_setting('abliner_base_url', 'https://abliner.net/api/v1'),
            'currency' => 'TZS',
            'sandbox' => $sandbox,
        ]);
    }
    return null;
}

function bw_payment_resolve_provider(string $currency, ?string $requested = null): ?BwPaymentProvider {
    $currency = strtoupper(trim($currency));
    $provider = strtolower(trim((string)$requested));
    if ($provider === '') $provider = bw_payment_default_provider_for_currency($currency);
    // enforce currency/provider match
    if ($currency === 'KES' && $provider !== 'paystack') $provider = 'paystack';
    if ($currency === 'TZS' && !in_array($provider, ['harakapay','abliner'], true)) $provider = bw_payment_default_provider_for_currency('TZS');
    return bw_payment_provider_for($provider, $currency);
}