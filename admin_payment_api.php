<?php
/**
 * Public plan admin API (super admin session auth via MT-API auth.php token).
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/lib/common.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/mikrotik_store.php';

header('Content-Type: application/json; charset=utf-8');
$token = $_GET['token'] ?? ($_SERVER['HTTP_X_MT_TOKEN'] ?? '');
$body = pay_body();
if (!$token && isset($body['token'])) $token = $body['token'];
$username = getUsernameFromToken((string)$token);
if ($username === null || !isAdminUsername($username)) { http_response_code(403); echo json_encode(['success'=>false,'message'=>'Admin only']); exit; }

$action = (string)($_GET['action'] ?? $body['action'] ?? 'list');
$pdo = pay_db();

try {
    if ($action === 'list') {
        $rows = $pdo->query('SELECT * FROM plans ORDER BY router_identity ASC, sort_order ASC, created_at DESC')->fetchAll();
        $settings = pay_settings_all();
        // hide secrets
        $safe = [];
        foreach ($settings as $k=>$v) {
            if (preg_match('/secret|api_key|private/i', $k)) $safe[$k] = ($v !== '' ? '***set***' : '');
            else $safe[$k] = $v;
        }
        $safe['sandbox_mode'] = pay_setting('sandbox_mode','1');
        $safe['active_tz_provider'] = pay_setting('active_tz_provider','harakapay');
        pay_ok(['plans'=>$rows,'settings'=>$safe]);
    }

    if ($action === 'save_plan') {
        $id = pay_clean((string)($body['id'] ?? ''), 64);
        $isNew = $id === '';
        if ($isNew) $id = pay_random_id('plan');
        $name = pay_clean((string)($body['name'] ?? ''), 80);
        $routerIdentity = pay_clean((string)($body['router_identity'] ?? ''), 128);
        $profile = pay_clean((string)($body['profile'] ?? 'default'), 64);
        $server = pay_clean((string)($body['server'] ?? 'all'), 64);
        $currency = strtoupper(pay_clean((string)($body['currency'] ?? 'KES'), 8));
        if (!in_array($currency, ['KES','TZS'], true)) pay_fail('Currency must be KES or TZS', 422);
        $price = (int)($body['price_cents'] ?? 0);
        if ($price <= 0) pay_fail('Price must be greater than 0', 422);
        $duration = max(0, (int)($body['duration_minutes'] ?? 0));
        $dataMb = max(0, (int)($body['data_limit_mb'] ?? 0));
        $autoLogin = !empty($body['auto_login']) ? 1 : 0;
        $codeLogin = !empty($body['code_login']) ? 1 : 0;
        $active = isset($body['active']) ? (!empty($body['active']) ? 1 : 0) : 1;
        $sort = (int)($body['sort_order'] ?? 0);
        if ($name === '') pay_fail('Plan name is required', 422);

        if ($isNew) {
            $stmt = $pdo->prepare('INSERT INTO plans (id,name,router_identity,profile,server,price_cents,currency,duration_minutes,data_limit_mb,auto_login,code_login,active,sort_order,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $stmt->execute([$id,$name,$routerIdentity,$profile,$server,$price,$currency,$duration,$dataMb,$autoLogin,$codeLogin,$active,$sort,pay_now()]);
        } else {
            $stmt = $pdo->prepare('UPDATE plans SET name=?,router_identity=?,profile=?,server=?,price_cents=?,currency=?,duration_minutes=?,data_limit_mb=?,auto_login=?,code_login=?,active=?,sort_order=? WHERE id=?');
            $stmt->execute([$name,$routerIdentity,$profile,$server,$price,$currency,$duration,$dataMb,$autoLogin,$codeLogin,$active,$sort,$id]);
        }
        pay_ok(['id'=>$id,'message'=>'Plan saved']);
    }

    if ($action === 'delete_plan') {
        $id = pay_clean((string)($body['id'] ?? ''), 64);
        $stmt = $pdo->prepare('DELETE FROM plans WHERE id=?');
        $stmt->execute([$id]);
        pay_ok(['message'=>'Plan deleted']);
    }

    if ($action === 'save_settings') {
        $allowed = ['sandbox_mode','active_tz_provider','paystack_secret_key','paystack_public_key','paystack_base_url','harakapay_api_key','harakapay_base_url','harakapay_webhook_secret','abliner_api_key','abliner_base_url','abliner_webhook_secret','portal_title'];
        foreach ($allowed as $k) {
            if (array_key_exists($k, $body)) {
                $val = (string)$body[$k];
                if ($val === '***set***') continue; // don't overwrite secrets with mask
                if ($k === 'active_tz_provider' && !in_array($val, ['harakapay','abliner'], true)) $val = 'harakapay';
                if ($k === 'sandbox_mode') $val = !empty($body[$k]) && $body[$k] !== '0' ? '1' : '0';
                pay_set_setting($k, pay_clean($val, 255));
            }
        }
        pay_ok(['message'=>'Settings saved']);
    }

    if ($action === 'orders') {
        $rows = $pdo->query('SELECT * FROM orders ORDER BY created_at DESC LIMIT 200')->fetchAll();
        pay_ok(['orders'=>$rows]);
    }

    if ($action === 'provision_order') {
        require_once __DIR__ . '/lib/provision.php';
        $id = pay_clean((string)($body['id'] ?? ''), 80);
        $o = pay_get_order($id);
        if (!$o) pay_fail('Order not found', 404);
        if (!in_array($o['status'], ['paid','provision_failed','provisioned'], true)) pay_fail('Order not paid/provisionable', 409);
        if ($o['status'] !== 'provisioned') pay_update_order($id, ['status'=>'paid']);
        $res = provisionOrder($id);
        pay_ok(['result'=>$res,'order'=>pay_get_order($id)]);
    }

    pay_fail('Unknown action', 400);
} catch (Throwable $e) {
    pay_fail($e->getMessage(), 500, 'server_error');
}