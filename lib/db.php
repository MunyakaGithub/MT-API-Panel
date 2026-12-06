<?php
declare(strict_types=1);
require_once __DIR__ . '/common.php';

function pay_db_path(): string { return __DIR__ . '/../data/payments.sqlite'; }

function pay_db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $dir = dirname(pay_db_path());
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $pdo = new PDO('sqlite:' . pay_db_path(), null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('PRAGMA foreign_keys=ON');
    pay_db_migrate($pdo);
    return $pdo;
}

function pay_db_migrate(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS plans (
        id TEXT PRIMARY KEY,
        name TEXT NOT NULL,
        router_identity TEXT NOT NULL DEFAULT '',
        profile TEXT NOT NULL DEFAULT 'default',
        server TEXT NOT NULL DEFAULT 'all',
        price_cents INTEGER NOT NULL DEFAULT 0,
        currency TEXT NOT NULL DEFAULT 'KES',
        duration_minutes INTEGER NOT NULL DEFAULT 0,
        data_limit_mb INTEGER NOT NULL DEFAULT 0,
        auto_login INTEGER NOT NULL DEFAULT 1,
        code_login INTEGER NOT NULL DEFAULT 0,
        active INTEGER NOT NULL DEFAULT 1,
        sort_order INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS orders (
        id TEXT PRIMARY KEY,
        reference TEXT NOT NULL UNIQUE,
        plan_id TEXT NOT NULL,
        router_identity TEXT NOT NULL,
        router_owner TEXT NOT NULL DEFAULT '',
        amount_cents INTEGER NOT NULL DEFAULT 0,
        currency TEXT NOT NULL DEFAULT 'KES',
        phone TEXT NOT NULL DEFAULT '',
        mac TEXT NOT NULL DEFAULT '',
        ip TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'pending',
        provider TEXT NOT NULL DEFAULT '',
        gateway_ref TEXT NOT NULL DEFAULT '',
        username TEXT NOT NULL DEFAULT '',
        password TEXT NOT NULL DEFAULT '',
        provision_error TEXT NOT NULL DEFAULT '',
        provision_attempts INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL,
        paid_at TEXT,
        provisioned_at TEXT,
        meta_json TEXT NOT NULL DEFAULT '{}'
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_orders_reference ON orders(reference)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_orders_status ON orders(status)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS order_events (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        order_id TEXT NOT NULL,
        event TEXT NOT NULL,
        payload_json TEXT NOT NULL DEFAULT '{}',
        created_at TEXT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
        key TEXT PRIMARY KEY,
        value TEXT NOT NULL DEFAULT ''
    )");
}

function pay_setting(string $key, $default = null) {
    $stmt = pay_db()->prepare('SELECT value FROM settings WHERE key = ? LIMIT 1');
    $stmt->execute([$key]);
    $v = $stmt->fetchColumn();
    return $v === false ? $default : $v;
}
function pay_set_setting(string $key, string $value): void {
    $stmt = pay_db()->prepare('INSERT INTO settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value');
    $stmt->execute([$key, $value]);
}
function pay_settings_all(): array {
    $rows = pay_db()->query('SELECT key,value FROM settings')->fetchAll();
    $out = [];
    foreach ($rows as $r) $out[(string)$r['key']] = (string)$r['value'];
    return $out;
}

function pay_order_event(string $orderId, string $event, array $payload = []): void {
    $stmt = pay_db()->prepare('INSERT INTO order_events(order_id,event,payload_json,created_at) VALUES(?,?,?,?)');
    $stmt->execute([$orderId, $event, json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES), pay_now()]);
}

function pay_get_order(string $id): ?array {
    $stmt = pay_db()->prepare('SELECT * FROM orders WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $r = $stmt->fetch();
    return $r ?: null;
}
function pay_get_order_by_reference(string $ref): ?array {
    $stmt = pay_db()->prepare('SELECT * FROM orders WHERE reference = ? LIMIT 1');
    $stmt->execute([$ref]);
    $r = $stmt->fetch();
    return $r ?: null;
}
function pay_get_order_by_gateway_ref(string $ref): ?array {
    $stmt = pay_db()->prepare('SELECT * FROM orders WHERE gateway_ref = ? AND gateway_ref != "" LIMIT 1');
    $stmt->execute([$ref]);
    $r = $stmt->fetch();
    return $r ?: null;
}

function pay_update_order(string $id, array $fields): void {
    if (!$fields) return;
    $sets = []; $params = [];
    foreach ($fields as $k => $v) { $sets[] = "$k = ?"; $params[] = $v; }
    $params[] = $id;
    $stmt = pay_db()->prepare('UPDATE orders SET ' . implode(', ', $sets) . ' WHERE id = ?');
    $stmt->execute($params);
}