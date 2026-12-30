<?php
// Mock of the CWP API v2 endpoints the module uses, shaped like the public documentation.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$dir = getenv('MOCK_DIR');
function out($status, $body, $type = 'application/json')
{
    http_response_code($status);
    header('Content-Type: ' . $type);
    echo json_encode($body);
    exit;
}
function problem($status, $code, $detail)
{
    out($status, ['status' => $status, 'code' => $code, 'detail' => $detail], 'application/problem+json');
}
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if ($auth !== 'Bearer cwp2_0123456789ab_' . str_repeat('A', 24)) {
    problem(401, 'invalid_token', 'Unknown token.');
}
$accounts = [
    ['username' => 'john', 'domain' => 'good.test', 'ip_address' => '203.0.113.10', 'reseller' => null, 'is_reseller' => false],
    ['username' => 'mary', 'domain' => 'moved.test', 'ip_address' => '203.0.113.10', 'reseller' => 'acme', 'is_reseller' => false],
    ['username' => 'acme', 'domain' => 'proxied.test', 'ip_address' => '203.0.113.10', 'reseller' => null, 'is_reseller' => true],
    ['username' => 'gone', 'domain' => 'missing.test', 'ip_address' => '203.0.113.10', 'reseller' => '1'],
];
for ($i = 1; $i <= 251; $i++) {
    $accounts[] = ['username' => "bulk$i", 'domain' => "bulk$i.test", 'ip_address' => '203.0.113.10', 'reseller' => null, 'is_reseller' => false];
}
if ($path === '/v2/accounts') {
    $per = min(200, (int) ($_GET['per_page'] ?? 50));
    $page = (int) ($_GET['page'] ?? 1);
    out(200, ['data' => array_slice($accounts, ($page - 1) * $per, $per),
        'meta' => ['pagination' => ['page' => $page, 'per_page' => $per, 'total' => count($accounts), 'total_pages' => (int) ceil(count($accounts) / $per)]]]);
}
if ($path === '/v2/ips') {
    out(200, ['data' => [['ip' => '203.0.113.10', 'version' => 4, 'shared' => true], ['ip' => '203.0.113.11', 'version' => 4, 'shared' => false], ['ip' => '2001:db8::10', 'version' => 6]]]);
}
if ($path === '/v2/tokens/self') {
    out(200, ['data' => ['scopes' => is_file("$dir/noscope") ? ['accounts:read'] : ['accounts:read', 'domains:write', 'server:*'], 'expires' => 1830000000, 'owner' => 'root']]);
}
if ($path === '/v2/server') {
    out(200, ['data' => ['hostname' => 'server.example.com', 'cwp_version' => '2.0.81', 'accounts' => count($accounts)]]);
}
if (preg_match('#^/v2/accounts/([^/]+)/domains$#', $path, $m)) {
    if ($m[1] === 'gone') {
        problem(404, 'account_not_found', 'No such account.');
    }
    if ($m[1] === 'bulk5' && !is_file("$dir/limited")) {
        touch("$dir/limited");
        header('Retry-After: 7');
        problem(429, 'rate_limited', 'Slow down.');
    }
    foreach ($accounts as $a) {
        if ($a['username'] === $m[1]) {
            $d = [['domain' => $a['domain'], 'type' => 'main', 'path' => '/x', 'created' => null, 'ssl' => null]];
            if ($m[1] === 'john') {
                $d[] = ['domain' => 'second-ip.test', 'type' => 'addon', 'path' => '/x', 'created' => null, 'ssl' => null];
                $d[] = ['domain' => 'shop.good.test', 'type' => 'subdomain', 'parent' => 'good.test', 'path' => '/x', 'created' => null, 'ssl' => null];
                $d[] = ['domain' => 'v6.good.test', 'type' => 'subdomain', 'parent' => 'good.test', 'path' => '/x', 'created' => null, 'ssl' => null];
            }
            out(200, ['data' => $d]);
        }
    }
}
problem(404, 'not_found', 'Not found.');
