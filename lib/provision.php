<?php
declare(strict_types=1);
/**
 * Custom MT-API provisioner (NOT Bongowifi simple provisioning).
 * Creates hotspot user/voucher on the target MikroTik after confirmed payment.
 */
require_once __DIR__ . '/../mikrotik_store.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/common.php';

use RouterOS\Client;
use RouterOS\Query;

function prov_load_autoload(): void {
    $a = __DIR__ . '/../vendor/autoload.php';
    if (file_exists($a)) require_once $a;
}

function prov_fail(string $msg): void { throw new RuntimeException($msg); }

function prov_router_client(array $router): Client {
    prov_load_autoload();
    if (!class_exists(Client::class)) prov_fail('RouterOS API client not installed (composer install).');
    return new Client([
        'host' => $router['host'],
        'user' => $router['user'],
        'pass' => $router['pass'],
        'port' => (int)($router['port'] ?? 8728),
    ]);
}

function prov_q(Client $client, string $path, array $args = []) {
    $q = new Query($path);
    foreach ($args as $k => $v) $q->equal($k, $v);
    $res = $client->query($q)->read();
    if (is_array($res) && isset($res['after']['message'])) {
        throw new RuntimeException('Router: ' . $res['after']['message']);
    }
    return $res;
}
function prov_qw(Client $client, string $path, array $args = []) {
    $q = new Query($path);
    foreach ($args as $k => $v) $q->where($k, $v);
    $res = $client->query($q)->read();
    if (is_array($res) && isset($res['after']['message'])) {
        throw new RuntimeException('Router: ' . $res['after']['message']);
    }
    return $res;
}

function prov_find_router(string $routerIdentity): ?array {
    $routerIdentity = trim($routerIdentity);
    // format owner:identity
    $owner = null; $id = $routerIdentity;
    if (strpos($routerIdentity, ':') !== false) {
        [$owner, $id] = explode(':', $routerIdentity, 2);
        $owner = preg_replace('/[^a-z0-9_]/', '', strtolower($owner));
    }
    if ($owner) {
        foreach (loadMikrotiks($owner) as $m) {
            if ((string)$m['identity'] === (string)$id) { $m['owner'] = $owner; return $m; }
        }
        return null;
    }
    // fallback: search all
    foreach (loadAllMikrotiks() as $m) {
        if ((string)$m['identity'] === (string)$id) return $m;
    }
    return null;
}

function prov_generate_code(int $len = 6): string {
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $out = '';
    for ($i=0; $i<$len; $i++) $out .= $chars[random_int(0, strlen($chars)-1)];
    return $out;
}

function prov_router_has_user(Client $client, string $name): bool {
    $res = prov_qw($client, '/ip/hotspot/user/print', ['name' => $name]);
    return is_array($res) && count($res) > 0 && isset($res[0]['.id']);
}

/**
 * Provision a paid order. Idempotent. Returns ['ok'=>bool,'order'=>array,'message'=>string]
 */
function provisionOrder(string $orderId): array {
    $pdo = pay_db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ? LIMIT 1');
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();
        if (!$order) { $pdo->rollBack(); return ['ok'=>false,'message'=>'Order not found']; }

        $status = (string)$order['status'];
        if ($status === 'provisioned' && (string)$order['username'] !== '') {
            $pdo->commit();
            return ['ok'=>true,'order'=>$order,'message'=>'Already provisioned'];
        }
        if (!in_array($status, ['paid','provision_failed'], true)) {
            $pdo->commit();
            return ['ok'=>false,'order'=>$order,'message'=>'Order is not paid (status=' . $status . ')'];
        }

        $planStmt = $pdo->prepare('SELECT * FROM plans WHERE id = ? LIMIT 1');
        $planStmt->execute([(string)$order['plan_id']]);
        $plan = $planStmt->fetch();
        if (!$plan) { $pdo->rollBack(); return ['ok'=>false,'order'=>$order,'message'=>'Plan not found']; }

        $router = prov_find_router((string)$order['router_identity']);
        if (!$router) {
            pay_update_order($orderId, ['status'=>'provision_failed','provision_error'=>'Router not found: '.$order['router_identity'],'provision_attempts'=>(int)$order['provision_attempts']+1]);
            pay_order_event($orderId,'provision_failed',['error'=>'Router not found']);
            $pdo->commit();
            return ['ok'=>false,'message'=>'Router not found'];
        }

        // deterministic username per order for idempotency
        $username = (string)$order['username'];
        $password = (string)$order['password'];
        if ($username === '') {
            $username = 'p' . substr(preg_replace('/[^A-Z0-9]/','', strtoupper($order['reference'])), -8);
            if (strlen($username) < 4) $username = 'p' . prov_generate_code(6);
            $password = prov_generate_code(6);
        }

        $comment = 'mtpay:' . $order['reference'];
        $client = prov_router_client($router);

        // idempotency: if user already exists (by name/comment), don't duplicate
        $existing = prov_qw($client, '/ip/hotspot/user/print', ['name' => $username]);
        if (is_array($existing) && isset($existing[0]['.id'])) {
            // already there
        } else {
            $args = [
                'name' => $username,
                'password' => $password,
                'profile' => (string)($plan['profile'] ?: 'default'),
                'comment' => $comment,
            ];
            $server = trim((string)($plan['server'] ?? ''));
            if ($server !== '' && strtolower($server) !== 'all') $args['server'] = $server;
            $limitMin = (int)($plan['duration_minutes'] ?? 0);
            if ($limitMin > 0) $args['limit-uptime'] = ($limitMin * 60) . 's';
            $limitMb = (int)($plan['data_limit_mb'] ?? 0);
            if ($limitMb > 0) $args['limit-bytes-total'] = (string)($limitMb * 1024 * 1024);
            $mac = pay_normalise_mac($order['mac'] ?? '');
            if (!empty($plan['mac_bind']) && $mac !== '') $args['mac-address'] = $mac;
            prov_q($client, '/ip/hotspot/user/add', $args);
        }

        // mark provisioned
        pay_update_order($orderId, [
            'status' => 'provisioned',
            'username' => $username,
            'password' => $password,
            'provision_error' => '',
            'provisioned_at' => pay_now(),
        ]);
        pay_order_event($orderId,'provisioned',['username'=>$username,'router'=>$order['router_identity']]);
        $pdo->commit();
        $fresh = pay_get_order($orderId);
        return ['ok'=>true,'order'=>$fresh ?: $order,'message'=>'Provisioned'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        try {
            pay_update_order($orderId, [
                'status' => 'provision_failed',
                'provision_error' => substr($e->getMessage(), 0, 500),
                'provision_attempts' => ((int)($order['provision_attempts'] ?? 0) + 1),
            ]);
            pay_order_event($orderId,'provision_failed',['error'=>$e->getMessage()]);
        } catch (Throwable $ignore) {}
        pay_log('provision failed order='.$orderId.' err='.$e->getMessage());
        return ['ok'=>false,'message'=>'Provisioning failed: ' . $e->getMessage()];
    }
}