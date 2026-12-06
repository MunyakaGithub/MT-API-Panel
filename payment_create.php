<?php
declare(strict_types=1);
/**
 * Public create-payment endpoint (adapted from Bongowifi portal_payment_actions.php flow).
 * POST JSON: { plan_id, router, owner?, phone, mac?, ip?, email?, provider? }
 */
require_once __DIR__ . '/lib/common.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/payment_provider.php';
require_once __DIR__ . '/lib/payment_provider_paystack.php';
require_once __DIR__ . '/lib/payment_provider_harakapay.php';
require_once __DIR__ . '/lib/payment_provider_abliner.php';
require_once __DIR__ . '/mikrotik_store.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') pay_fail('POST required', 405, 'method_not_allowed');

$body = pay_body();
$planId = pay_clean((string)($body['plan_id'] ?? ''), 64);
$routerIdentity = pay_clean((string)($body['router'] ?? $body['identity'] ?? ''), 128);
$owner = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($body['owner'] ?? '')));
$phone = pay_clean((string)($body['phone'] ?? ''), 32);
$mac = pay_normalise_mac($body['mac'] ?? '');
$ip = pay_clean((string)($body['ip'] ?? ''), 64);
$email = pay_clean((string)($body['email'] ?? ''), 120);
$requestedProvider = pay_clean((string)($body['provider'] ?? ''), 32);

if ($planId === '') pay_fail('Plan is required', 422, 'validation_failed');

// resolve router (public-safe: only routers that exist)
$router = null;
$routerKey = $routerIdentity;
if ($owner !== '' && strpos($routerIdentity, ':') === false) {
    $routerKey = $owner . ':' . $routerIdentity;
    foreach (loadMikrotiks($owner) as $m) { if ((string)$m['identity'] === (string)$routerIdentity) { $m['owner']=$owner; $router=$m; break; } }
} else {
    $router = prov_find_router_simple($routerKey);
}
if (!$router) pay_fail('Router not found', 404, 'router_not_found');
$routerKey = strtolower($router['owner'] ?? $owner ?: 'admin') . ':' . (string)$router['identity'];

function prov_find_router_simple(string $routerIdentity): ?array {
    $owner = null; $id = $routerIdentity;
    if (strpos($routerIdentity, ':') !== false) { [$owner,$id] = explode(':', $routerIdentity, 2); $owner = preg_replace('/[^a-z0-9_]/','',strtolower($owner)); }
    if ($owner) { foreach (loadMikrotiks($owner) as $m) { if ((string)$m['identity']===(string)$id) { $m['owner']=$owner; return $m; } } return null; }
    foreach (loadAllMikrotiks() as $m) { if ((string)$m['identity']===(string)$id) return $m; }
    return null;
}

$pdo = pay_db();
$stmt = $pdo->prepare('SELECT * FROM plans WHERE id = ? AND active = 1 LIMIT 1');
$stmt->execute([$planId]);
$plan = $stmt->fetch();
if (!$plan) pay_fail('Plan not found', 404, 'plan_not_found');

// plan must belong to router (or be global for that router identity)
$planRouter = (string)$plan['router_identity'];
if ($planRouter !== '' && $planRouter !== $routerKey && $planRouter !== (string)$router['identity']) {
    pay_fail('Plan not available for this router', 422, 'plan_router_mismatch');
}

$currency = strtoupper((string)$plan['currency'] ?: 'KES');
$providerObj = bw_payment_resolve_provider($currency, $requestedProvider);
if (!$providerObj) pay_fail('No payment provider available for this currency', 503, 'provider_unavailable');

$phone = bw_payment_normalise_phone_for_currency($phone, $currency);
if ($phone === '') {
    $msg = $currency === 'KES' ? 'Enter a valid Kenyan phone number (07xxxxxxxx)' : 'Enter a valid Tanzanian phone number (07xxxxxxxx)';
    pay_fail($msg, 422, 'invalid_phone');
}

// rate limit simple (file based)
$rlKey = sha1('create|' . pay_client_ip() . '|' . $phone);
$rlFile = __DIR__ . '/data/rl_' . $rlKey . '.json';
$rl = ['n'=>0,'t'=>time()];
if (file_exists($rlFile)) { $tmp = json_decode((string)@file_get_contents($rlFile), true); if (is_array($tmp)) $rl = $tmp; }
if (time() - (int)$rl['t'] > 600) $rl = ['n'=>0,'t'=>time()];
$rl['n'] = (int)$rl['n'] + 1;
@file_put_contents($rlFile, json_encode($rl));
if ($rl['n'] > 10) pay_fail('Too many payment attempts. Please wait a few minutes.', 429, 'rate_limited');

if ($mac !== '' && !pay_valid_mac($mac)) $mac = '';
if ($ip !== '' && !pay_valid_ip($ip)) $ip = '';

$amount = (int)$plan['price_cents']; // provider-native units: KES cents, TZS whole shillings
if ($amount <= 0) pay_fail('Plan price is invalid', 422, 'invalid_amount');

$orderId = pay_random_id('ord');
$reference = pay_reference();
$now = pay_now();

$ins = $pdo->prepare('INSERT INTO orders (id,reference,plan_id,router_identity,router_owner,amount_cents,currency,phone,mac,ip,status,provider,gateway_ref,username,password,provision_error,provision_attempts,created_at,meta_json)
 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
$ins->execute([
    $orderId, $reference, $planId, $routerKey, (string)($router['owner'] ?? $owner), $amount, $currency, $phone, $mac, $ip,
    'pending', $providerObj->name(), '', '', '', '', 0, $now,
    json_encode(['plan_name'=>$plan['name'],'email'=>$email,'auto_login'=>(int)$plan['auto_login'],'code_login'=>(int)$plan['code_login']], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)
]);
pay_order_event($orderId, 'created', ['reference'=>$reference,'plan'=>$planId,'provider'=>$providerObj->name(),'amount'=>$amount,'currency'=>$currency]);

$callbackUrl = pay_base_url() . '/payment_webhook.php?provider=' . rawurlencode($providerObj->name());
$init = $providerObj->initiate([
    'phone' => $phone,
    'amount' => $amount,
    'currency' => $currency,
    'reference' => $reference,
    'internalReference' => $orderId,
    'description' => (string)$plan['name'],
    'callbackUrl' => $callbackUrl,
    'email' => $email,
]);

if (!($init['success'] ?? false)) {
    pay_update_order($orderId, ['status'=>'failed', 'provision_error'=>(string)($init['message'] ?? 'Provider init failed')]);
    pay_order_event($orderId, 'init_failed', $init);
    pay_fail((string)($init['message'] ?? 'Payment could not be started.'), 502, (string)($init['code'] ?? 'provider_error'));
}

$providerRef = (string)($init['providerRef'] ?? $init['checkoutId'] ?? '');
pay_update_order($orderId, ['gateway_ref'=>$providerRef]);
pay_order_event($orderId, 'init_ok', $init);

$initStatus = bw_payment_normalise_status((string)($init['status'] ?? 'pending'));
if (in_array($initStatus, ['failed','expired'], true)) {
    pay_update_order($orderId, ['status'=>'failed', 'provision_error'=>(string)($init['message'] ?? 'Provider rejected')]);
}

$order = pay_get_order($orderId);
pay_ok([
    'message' => (string)($init['message'] ?? 'Payment request sent. Confirm on your phone.'),
    'order' => [
        'id' => $orderId,
        'reference' => $reference,
        'status' => $order['status'] ?? 'pending',
        'amount' => $amount,
        'currency' => $currency,
        'provider' => $providerObj->name(),
        'plan_name' => $plan['name'],
        'auto_login' => (int)$plan['auto_login'] === 1,
        'code_login' => (int)$plan['code_login'] === 1,
    ],
]);