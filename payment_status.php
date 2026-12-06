<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/common.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/payment_provider.php';
require_once __DIR__ . '/lib/payment_provider_paystack.php';
require_once __DIR__ . '/lib/payment_provider_harakapay.php';
require_once __DIR__ . '/lib/payment_provider_abliner.php';
require_once __DIR__ . '/lib/provision.php';

header('Access-Control-Allow-Origin: *');
header('Content-Type: application/json; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

$id = pay_clean((string)($_GET['id'] ?? $_GET['order_id'] ?? ''), 80);
$reference = pay_clean((string)($_GET['reference'] ?? ''), 80);
if ($id === '' && $reference === '') {
    $body = pay_body();
    $id = pay_clean((string)($body['id'] ?? $body['order_id'] ?? ''), 80);
    $reference = pay_clean((string)($body['reference'] ?? ''), 80);
}
$order = null;
if ($id !== '') $order = pay_get_order($id);
if (!$order && $reference !== '') $order = pay_get_order_by_reference($reference);
if (!$order) pay_fail('Order not found', 404, 'not_found');

// reconcile pending with provider status (best effort)
if ($order['status'] === 'pending' && !empty($order['gateway_ref'])) {
    try {
        $provider = bw_payment_provider_for((string)$order['provider'], (string)$order['currency']);
        if ($provider) {
            $st = $provider->status((string)$order['reference']);
            $norm = bw_payment_normalise_status((string)($st['status'] ?? 'pending'));
            if ($norm === 'paid') {
                pay_update_order($order['id'], ['status'=>'paid','paid_at'=>pay_now(),'provision_error'=>'']);
                pay_order_event($order['id'], 'status_reconciled_paid', $st);
                provisionOrder($order['id']);
                $order = pay_get_order($order['id']);
            } elseif (in_array($norm, ['failed','expired'], true)) {
                pay_update_order($order['id'], ['status'=>$norm]);
                pay_order_event($order['id'], 'status_reconciled_'.$norm, $st);
                $order = pay_get_order($order['id']);
            }
        }
    } catch (Throwable $e) { pay_log('status reconcile error: '.$e->getMessage()); }
}

$meta = json_decode((string)($order['meta_json'] ?? '{}'), true);
if (!is_array($meta)) $meta = [];
$autoLogin = !empty($meta['auto_login']);
$codeLogin = !empty($meta['code_login']);
$provisioned = $order['status'] === 'provisioned';

$resp = [
    'success' => true,
    'order' => [
        'id' => $order['id'],
        'reference' => $order['reference'],
        'status' => $order['status'],
        'amount' => (int)$order['amount_cents'],
        'currency' => $order['currency'],
        'provider' => $order['provider'],
        'plan_name' => $meta['plan_name'] ?? '',
        'auto_login' => $autoLogin,
        'code_login' => $codeLogin,
        'provisioned' => $provisioned,
        'paid' => in_array($order['status'], ['paid','provisioned'], true),
    ],
];

if ($provisioned) {
    // expose credentials only for this order (by opaque id/reference known to caller)
    $resp['credentials'] = [
        'username' => $order['username'],
        'password' => $order['password'],
    ];
    $resp['login'] = [
        'username' => $order['username'],
        'password' => $order['password'],
        'auto_login' => $autoLogin,
        'code_login' => $codeLogin,
    ];
}
if ($order['status'] === 'provision_failed') {
    $resp['order']['message'] = 'Payment received. Activating your access...'; // don't leak internal error
}

pay_json($resp);