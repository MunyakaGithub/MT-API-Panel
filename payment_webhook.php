<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/common.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/payment_provider.php';
require_once __DIR__ . '/lib/payment_provider_paystack.php';
require_once __DIR__ . '/lib/payment_provider_harakapay.php';
require_once __DIR__ . '/lib/payment_provider_abliner.php';
require_once __DIR__ . '/lib/provision.php';

header('Content-Type: application/json; charset=utf-8');
$raw = file_get_contents('php://input') ?: '';
$headers = [];
foreach ($_SERVER as $k => $v) { if (str_starts_with($k, 'HTTP_') || $k === 'CONTENT_TYPE') $headers[$k] = $v; }
// also getallheaders fallback
if (function_exists('getallheaders')) { foreach (getallheaders() as $k=>$v) $headers[$k]=$v; }

$providerName = strtolower(pay_clean((string)($_GET['provider'] ?? ''), 32));
$referenceHint = pay_clean((string)($_GET['reference'] ?? $_GET['order_id'] ?? ''), 128);

function pay_webhook_respond($data, $code=200){ http_response_code($code); echo json_encode($data); exit; }

// Sandbox confirm endpoint (local testing only): POST JSON {reference, secret?} with sandbox header.
if (isset($_GET['sandbox_confirm']) && $_GET['sandbox_confirm'] === '1') {
    $body = json_decode($raw, true);
    if (!is_array($body)) $body = [];
    $ref = (string)($body['reference'] ?? $referenceHint);
    $sandbox = pay_setting('sandbox_mode', '1') === '1';
    if (!$sandbox) pay_webhook_respond(['success'=>false,'error'=>'Sandbox mode disabled'], 403);
    $order = pay_get_order_by_reference($ref);
    if (!$order) pay_webhook_respond(['success'=>false,'error'=>'Order not found'], 404);
    if ($order['status'] === 'provisioned') pay_webhook_respond(['success'=>true,'message'=>'Already provisioned','order'=>$order]);
    if (!in_array($order['status'], ['pending','failed','provision_failed','paid'], true)) pay_webhook_respond(['success'=>false,'error'=>'Invalid state'], 409);
    pay_update_order($order['id'], ['status'=>'paid','paid_at'=>pay_now(),'provision_error'=>'']);
    pay_order_event($order['id'], 'sandbox_paid', ['ref'=>$ref]);
    $prov = provisionOrder($order['id']);
    $fresh = pay_get_order($order['id']);
    pay_webhook_respond(['success'=>true,'provisioned'=>$prov['ok'] ?? false,'order'=>$fresh,'provision_message'=>$prov['message'] ?? '']);
}

// try to detect provider
$candidates = $providerName ? [$providerName] : ['paystack','harakapay','abliner'];
$event = null; $matchedProvider = null;
foreach ($candidates as $p) {
    $currency = ($p === 'paystack') ? 'KES' : 'TZS';
    $prov = bw_payment_provider_for($p, $currency);
    if (!$prov) continue;
    $secret = null;
    // per-provider secrets
    if ($p === 'paystack') $secret = (string)pay_setting('paystack_secret_key', '');
    if ($p === 'harakapay') $secret = (string)pay_setting('harakapay_webhook_secret', '');
    if ($p === 'abliner') $secret = (string)pay_setting('abliner_webhook_secret', '');
    $ev = $prov->verifyWebhook($raw, $headers, $secret !== '' ? $secret : null);
    if (is_array($ev)) { $event = $ev; $matchedProvider = $p; break; }
}

if (!$event) {
    // Fallback: sandbox unsigned payload with explicit sandbox header
    $sandbox = pay_setting('sandbox_mode', '1') === '1';
    if ($sandbox && bw_payment_header($headers, 'x-mtapi-sandbox') === '1') {
        $json = json_decode($raw, true);
        if (is_array($json)) {
            $event = [
                'provider' => $providerName ?: (string)($json['provider'] ?? 'sandbox'),
                'reference' => (string)($json['reference'] ?? $referenceHint),
                'providerRef' => (string)($json['providerRef'] ?? ''),
                'status' => bw_payment_normalise_status((string)($json['status'] ?? 'paid')),
                'amount' => (int)($json['amount'] ?? 0),
                'currency' => (string)($json['currency'] ?? ''),
                'raw' => $json,
            ];
            $matchedProvider = $event['provider'];
        }
    }
}

if (!$event) {
    pay_log('webhook rejected provider='.$providerName.' ip='.pay_client_ip());
    pay_webhook_respond(['success'=>false,'error'=>'Invalid webhook signature'], 400);
}

$reference = (string)($event['reference'] ?? $referenceHint);
if ($reference === '') pay_webhook_respond(['success'=>false,'error'=>'Missing reference'], 400);

$order = pay_get_order_by_reference($reference);
if (!$order && !empty($event['providerRef'])) $order = pay_get_order_by_gateway_ref((string)$event['providerRef']);
if (!$order) {
    pay_log('webhook unknown reference='.$reference);
    pay_webhook_respond(['success'=>false,'error'=>'Order not found'], 404);
}

// idempotent
if (in_array($order['status'], ['provisioned'], true)) {
    pay_webhook_respond(['success'=>true,'message'=>'Already provisioned']);
}

$status = bw_payment_normalise_status((string)($event['status'] ?? 'pending'));
pay_order_event($order['id'], 'webhook', ['provider'=>$matchedProvider,'status'=>$status,'event'=>$event]);

if ($status === 'paid') {
    if ($order['status'] !== 'paid' && $order['status'] !== 'provisioned') {
        pay_update_order($order['id'], ['status'=>'paid','paid_at'=>pay_now(),'gateway_ref'=> (string)($event['providerRef'] ?? $order['gateway_ref']),'provision_error'=>'']);
    }
    $prov = provisionOrder($order['id']);
    $fresh = pay_get_order($order['id']);
    pay_webhook_respond(['success'=>true,'status'=>'paid','provisioned'=>$prov['ok'] ?? false,'order_status'=>$fresh['status'] ?? 'paid']);
} elseif (in_array($status, ['failed','expired'], true)) {
    if (!in_array($order['status'], ['paid','provisioned'], true)) {
        pay_update_order($order['id'], ['status'=>$status, 'provision_error'=>'Payment '.$status]);
    }
    pay_webhook_respond(['success'=>true,'status'=>$status]);
} else {
    pay_webhook_respond(['success'=>true,'status'=>'pending']);
}