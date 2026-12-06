<?php
declare(strict_types=1);

function pay_json($data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function pay_fail(string $message, int $status = 400, string $code = 'bad_request'): void {
    pay_json(['success' => false, 'error' => $message, 'code' => $code], $status);
}
function pay_ok(array $data = []): void { pay_json(array_merge(['success' => true], $data)); }
function pay_body(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '', true);
    return is_array($data) ? $data : [];
}
function pay_clean(string $v, int $max = 128): string {
    $v = trim($v);
    if (strlen($v) > $max) $v = substr($v, 0, $max);
    return $v;
}
function pay_random_id(string $prefix = 'ord'): string { return $prefix . '_' . bin2hex(random_bytes(10)); }
function pay_reference(): string { return 'BW-' . strtoupper(bin2hex(random_bytes(6))); }
function pay_now(): string { return date('Y-m-d H:i:s'); }
function pay_normalise_mac($mac): string {
    $mac = strtoupper(trim((string)$mac));
    $mac = preg_replace('/[^0-9A-F]/', '', $mac) ?? '';
    if (strlen($mac) !== 12) return '';
    return implode(':', str_split($mac, 2));
}
function pay_valid_mac($mac): bool { return (bool)preg_match('/^([0-9A-F]{2}:){5}[0-9A-F]{2}$/', (string)$mac); }
function pay_valid_ip($ip): bool { return filter_var((string)$ip, FILTER_VALIDATE_IP) !== false; }
function pay_client_ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'); }
function pay_is_https(): bool {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    if (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') return true;
    return (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
}
function pay_base_url(): string {
    $scheme = pay_is_https() ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $script = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/MT-API')));
    return rtrim($scheme . '://' . $host . $script, '/');
}
function pay_log(string $msg): void {
    $line = '[' . date('c') . '] ' . $msg . "\n";
    @file_put_contents(__DIR__ . '/../data/payment.log', $line, FILE_APPEND);
}