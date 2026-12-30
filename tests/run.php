<?php
require __DIR__ . '/../module/dnsreport/bootstrap.php';
use CwpDnsReport\Checker;
use CwpDnsReport\Config;
use CwpDnsReport\Handler;
use CwpDnsReport\Reports;
use CwpDnsReport\Resolver;

$fails = 0;
$count = 0;
function check($label, $got, $want = true)
{
    global $fails, $count;
    $count++;
    if ($got !== $want) {
        $fails++;
        echo "FAIL $label\n  got  " . json_encode($got) . "\n  want " . json_encode($want) . "\n";
    }
}

$dir = sys_get_temp_dir() . '/dnsreport-test-' . getmypid();
mkdir($dir);
$pem = "$dir/cert.pem";
shell_exec("openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=test -keyout $dir/k -out $dir/c 2>/dev/null; cat $dir/c $dir/k > $pem");
$base = 20000 + getmypid() % 20000;
$procs = [];
$run = function ($args) use (&$procs, $dir) {
    $cmd = array_merge([PHP_BINARY], $args);
    $procs[] = proc_open('exec ' . implode(' ', array_map('escapeshellarg', $cmd)), [1 => ['file', '/dev/null', 'w'], 2 => ['file', "$dir/log", 'a']], $p, null, ['MOCK_DIR' => $dir] + getenv());
};
$run(['-S', '127.0.0.1:' . $base, __DIR__ . '/mock_api.php']);
$run([__DIR__ . '/tls_proxy.php', $base + 1, $base, $pem]);
$run([__DIR__ . '/mock_dns.php', $base + 2]);
register_shutdown_function(function () use (&$procs, $dir) {
    foreach ($procs as $p) {
        proc_terminate($p);
    }
    shell_exec('rm -rf ' . escapeshellarg($dir));
});
sleep(1);

$cfg = new Config("$dir/data");
$h = new Handler($cfg, $base + 2);
$post = function (array $in) use ($h, $cfg) {
    return $h->run('POST', $in + ['csrf' => $cfg->csrf()]);
};
$settings = ['host' => '127.0.0.1', 'port' => $base + 1, 'resolvers' => '127.0.0.1', 'extra_ips' => ''];
$good = 'cwp2_0123456789ab_' . str_repeat('A', 24);

// access
check('GET refused', $h->run('GET', ['do' => 'reports', 'csrf' => $cfg->csrf()])['ok'], false);
check('bad csrf refused', $h->run('POST', ['do' => 'reports', 'csrf' => 'x'])['ok'], false);
check('array csrf refused', $h->run('POST', ['do' => 'reports', 'csrf' => ['x']])['ok'], false);
check('private method refused', $post(['do' => 'api'])['ok'], false);
check('array action refused', $post(['do' => ['reports']])['ok'], false);

// settings
check('no token', $post(['do' => 'start', 'types' => ['main']])['code'], 'no_token');
check('bad token format', $post(['do' => 'settings', 'token' => 'abc'] + $settings)['ok'], false);
check('bad resolver', $post(['do' => 'settings', 'resolvers' => 'dns.google'] + $settings)['ok'], false);
$r = $post(['do' => 'settings', 'token' => 'cwp2_0123456789ab_' . str_repeat('B', 24)] + $settings);
check('settings saved', $r['ok']);
check('token never returned', strpos(json_encode($r), str_repeat('B', 24)), false);
check('config is root-only', fileperms("$dir/data/config.json") & 0777, 0600);
check('wrong token', $post(['do' => 'test'])['code'], 'invalid_token');
$post(['do' => 'settings', 'token' => $good] + $settings);
check('host change needs token', $post(['do' => 'settings', 'host' => 'other.example.com'] + $settings)['ok'], false);
$t = $post(['do' => 'test']);
check('test connection', [$t['server'], $t['version'], $t['accounts']], ['server.example.com', '2.0.81', 255]);
touch("$dir/noscope");
check('missing scopes named', $post(['do' => 'test'])['error'], 'The token works, but these permissions are missing: domains:read, server:read.');
unlink("$dir/noscope");

// full run
$s = $post(['do' => 'start', 'types' => ['main', 'addon', 'subdomain']]);
check('all pages read', $s['total'], 255);
$waits = [];
for ($i = 0; $i < 100; $i++) {
    $r = $post(['do' => 'step', 'job' => $s['job']]);
    if (!$r['ok'] || $r['finished']) {
        break;
    }
    if ($r['wait']) {
        $waits[] = $r['wait'];
    }
}
check('run finished', $r['finished'] ?? $r);
check('rate limit wait passed on', $waits, [7]);
$rep = $post(['do' => 'report', 'id' => $r['report']])['report'];
$by = array_column($rep['rows'], null, 'domain');
check('deleted account skipped', isset($by['missing.test']), false);
check('no account lost at rate limit', count($rep['rows']), 257);
check('summary', $rep['summary'], ['total' => 257, 'ok' => 252, 'proxied' => 1, 'warning' => 3, 'error' => 1, 'expired' => 0, 'unknown' => 0]);
foreach (['good.test' => 'ok', 'moved.test' => 'error', 'proxied.test' => 'proxied', 'second-ip.test' => 'warning', 'shop.good.test' => 'warning', 'v6.good.test' => 'warning', 'bulk7.test' => 'ok'] as $d => $st) {
    check("status of $d", $by[$d]['status'], $st);
}
check('NS with compression', $by['good.test']['ns'], ['ns1.good.test', 'ns2.good.test']);
check('MX', $by['good.test']['mx'], ['10 mail.good.test']);
check('reseller name', $by['moved.test']['reseller'], 'acme');
check('reseller account', $by['proxied.test']['reseller'], 'Reseller');
$csv = $post(['do' => 'csv', 'id' => $r['report']])['csv'];
check('csv lines', substr_count($csv, "\n"), 258);
check('csv formula escaped', strpos(Reports::csv(['rows' => [['username' => '=1+1'] + $by['good.test']]]), "'=1+1") !== false);
check('job removed', glob("$dir/data/jobs/*"), []);
check('path traversal refused', $post(['do' => 'report', 'id' => '../config'])['ok'], false);
check('delete', $post(['do' => 'delete', 'id' => $r['report']])['reports'], []);

// main domains only: missing.test comes from the account list
$s = $post(['do' => 'start', 'types' => ['main']]);
do {
    $r = $post(['do' => 'step', 'job' => $s['job']]);
} while ($r['ok'] && !$r['finished']);
$by = array_column($post(['do' => 'report', 'id' => $r['report']])['report']['rows'], null, 'domain');
check('nxdomain', [$by['missing.test']['status'], $by['missing.test']['reseller']], ['error', 'Reseller']);

// resolver and rules
$res = new Resolver(['127.0.0.1'], 0.3, $base + 2);
check('timeout', $res->lookup([['silent.test', 'A']])['silent.test|A']['rcode'], 'timeout');
check('invalid name', $res->lookup([['bad name', 'A']])['bad name|A']['rcode'], 'error');
check('garbage packets', [Resolver::parse('', 1, 'a.test', 'A'), Resolver::parse(str_repeat("\xc0", 40), 0xc0c0, 'a.test', 'A')], [null, null]);
check('cloudflare', array_map([Checker::class, 'isCloudflare'], ['104.16.0.1', '104.27.255.255', '104.28.0.1', '172.71.255.255', '172.72.0.1', '2606:4700::1', 'x']), [true, true, false, true, false, true, false]);
$a = function (...$v) {
    return ['rcode' => 'ok', 'values' => $v];
};
$nat = new Checker($res, ['10.0.0.5'], []);
check('NAT hint', strpos($nat->judge('10.0.0.5', $a('198.51.100.1'), $a())[1], 'NAT') !== false);
$nat = new Checker($res, ['10.0.0.5'], ['198.51.100.1']);
check('NAT extra IP', $nat->judge('10.0.0.5', $a('198.51.100.1'), $a())[0], 'ok');
check('empty account IP uses server IPs', (new Checker($res, ['203.0.113.10'], []))->judge('', $a('203.0.113.10'), $a())[0], 'ok');

echo $fails ? "$fails of $count checks failed\n" : "All $count checks passed\n";
exit($fails ? 1 : 0);
