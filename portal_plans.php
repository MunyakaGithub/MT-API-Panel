<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/common.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/mikrotik_store.php';

header('Access-Control-Allow-Origin: *');
header('Content-Type: application/json; charset=utf-8');

$routerIdentity = pay_clean((string)($_GET['router'] ?? $_GET['identity'] ?? ''), 128);
$owner = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($_GET['owner'] ?? '')));
if ($owner !== '' && strpos($routerIdentity, ':') === false) $routerKey = $owner . ':' . $routerIdentity;
else $routerKey = $routerIdentity;

$router = null;
$ownerId = null; $id = $routerKey;
if (strpos($routerKey, ':') !== false) { [$ownerId,$id] = explode(':', $routerKey, 2); $ownerId = preg_replace('/[^a-z0-9_]/','',strtolower($ownerId)); }
if ($ownerId) { foreach (loadMikrotiks($ownerId) as $m) { if ((string)$m['identity']===(string)$id) { $m['owner']=$ownerId; $router=$m; break; } } }
else { foreach (loadAllMikrotiks() as $m) { if ((string)$m['identity']===(string)$id) { $router=$m; $ownerId=$m['owner']??''; break; } } }
if (!$router) pay_fail('Router not found', 404, 'router_not_found');
$routerKey = strtolower($router['owner'] ?? $ownerId ?: 'admin') . ':' . (string)$router['identity'];

$pdo = pay_db();
$stmt = $pdo->prepare("SELECT id,name,price_cents,currency,duration_minutes,data_limit_mb,auto_login,code_login,profile FROM plans WHERE active=1 AND (router_identity=? OR router_identity=? OR router_identity='') ORDER BY sort_order ASC, price_cents ASC");
$stmt->execute([$routerKey, (string)$router['identity']]);
$plans = [];
foreach ($stmt->fetchAll() as $p) {
    $plans[] = [
        'id' => $p['id'],
        'name' => $p['name'],
        'price_cents' => (int)$p['price_cents'],
        'currency' => $p['currency'],
        'duration_minutes' => (int)$p['duration_minutes'],
        'data_limit_mb' => (int)$p['data_limit_mb'],
        'auto_login' => (int)$p['auto_login'] === 1,
        'code_login' => (int)$p['code_login'] === 1,
    ];
}
$defaultTz = pay_setting('active_tz_provider', 'harakapay');
pay_ok([
    'router' => ['identity' => (string)$router['identity'], 'name' => $router['name'], 'key' => $routerKey],
    'plans' => $plans,
    'payment' => [
        'tz_provider' => $defaultTz,
        'tz_providers' => ['harakapay','abliner'],
        'ke_provider' => 'paystack',
        'sandbox' => pay_setting('sandbox_mode','1') === '1',
    ],
]);