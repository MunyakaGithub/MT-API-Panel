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

$reference = pay_clean((string)($_GET['reference'] ?? $_POST['reference'] ?? ''), 80);
if ($reference === '') {
    $b = pay_body(); $reference = pay_clean((string)($b['reference'] ?? ''), 80);
}
$sandbox = pay_setting('sandbox_mode', '1') === '1';
if (!$sandbox) pay_fail('Sandbox mode disabled', 403, 'forbidden');
$order = pay_get_order_by_reference($reference);
if (!$order) pay_fail('Order not found', 404, 'not_found');

if (!in_array($order['status'], ['provisioned'], true)) {
    pay_update_order($order['id'], ['status'=>'paid','paid_at'=>pay_now(),'provision_error'=>'']);
    pay_order_event($order['id'], 'sandbox_confirm', ['by'=>'manual']);
    $prov = provisionOrder($order['id']);
}
$fresh = pay_get_order($order['id']);
pay_ok(['order'=>$fresh, 'message'=>'Sandbox payment confirmed.']);