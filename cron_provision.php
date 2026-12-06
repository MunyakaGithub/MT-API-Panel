<?php
declare(strict_types=1);
/**
 * Cron: retry paid-but-not-provisioned orders (custom MT-API provisioning).
 * Run every minute: php cron_provision.php
 */
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/common.php';
require_once __DIR__ . '/lib/provision.php';

$pdo = pay_db();
$stmt = $pdo->query("SELECT id, reference, status, provision_attempts, created_at FROM orders WHERE status IN ('paid','provision_failed') ORDER BY created_at ASC LIMIT 20");
$rows = $stmt->fetchAll();
$ok=0; $fail=0;
foreach ($rows as $r) {
    $attempts = (int)$r['provision_attempts'];
    if ($attempts > 20) continue;
    $res = provisionOrder((string)$r['id']);
    if (!empty($res['ok'])) { $ok++; echo "OK {$r['reference']}\n"; }
    else { $fail++; echo "FAIL {$r['reference']}: " . ($res['message'] ?? 'unknown') . "\n"; }
}
echo "done ok=$ok fail=$fail total=" . count($rows) . "\n";