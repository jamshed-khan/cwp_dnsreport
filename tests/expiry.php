<?php
require __DIR__ . '/../module/dnsreport/bootstrap.php';
use CwpDnsReport\Checker;
use CwpDnsReport\Expiry;
use CwpDnsReport\Reports;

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
$dir = sys_get_temp_dir() . '/dnsreport-expiry-' . getmypid();
mkdir($dir);
shell_exec("openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=test -keyout $dir/k -out $dir/c 2>/dev/null; cat $dir/c $dir/k > $dir/both");
$base = 40000 + getmypid() % 20000;
$procs = [];
foreach ([['-S', "127.0.0.1:$base", __DIR__ . '/mock_registry.php'], [__DIR__ . '/tls_proxy.php', $base + 1, $base, "$dir/both"], [__DIR__ . '/mock_registry.php', $base + 2]] as $args) {
    $procs[] = proc_open('exec ' . implode(' ', array_map('escapeshellarg', array_merge([PHP_BINARY], $args))), [1 => ['file', '/dev/null', 'w'], 2 => ['file', "$dir/log", 'a']], $p, null, ['MOCK_DIR' => $dir, 'MOCK_TLS' => $base + 1] + getenv());
}
register_shutdown_function(function () use (&$procs, $dir) {
    foreach ($procs as $p) {
        proc_terminate($p);
    }
    shell_exec('rm -rf ' . escapeshellarg($dir));
});
sleep(1);

check('registrable names', array_map([Expiry::class, 'registrable'], ['a.com', 'www.a.com', 'a.com.pk', 'x.y.a.com.pk', 'shop.a.pk', 'a.co.uk', 'a.uk.com', '*.a.net', 'com.pk']), ['a.com', 'a.com', 'a.com.pk', 'a.com.pk', 'a.pk', 'a.co.uk', 'a.uk.com', 'a.net', 'com.pk']);
$d = function ($s) {
    $t = Expiry::date($s);
    return $t === null ? null : gmdate('Y-m-d', $t);
};
check('date formats', array_map($d, ['2027-07-23T05:17:57Z', '2027-07-23', '2027.07.23', '20270723', '23-Jul-2027', '23 July 2027', '23/07/2027', '05/06/2027', '2027-02-31', 'soon']), ['2027-07-23', '2027-07-23', '2027-07-23', '2027-07-23', '2027-07-23', '2027-07-23', '2027-07-23', null, null, null]);
check('last day still counts', Expiry::readWhois('Expiry Date: ' . gmdate('Y-m-d') . "\n")['state'], 'active');
// layout of real PKNIC records
$pknic = function ($d, $date) {
    return "# WHOIS .PK Domains (PKNIC)\n\n    Domain: $d\n    Status: Domain is Registered\n    \n\n    Creation Date: 2000-10-18\n    Expiry Date: $date\n    Name Server: ns1.example.com\n    Name Server: \n\n";
};
foreach (['a.pk', 'a.com.pk', 'a.net.pk', 'a.org.pk', 'a.edu.pk', 'a.gov.pk', 'a.res.pk'] as $n) {
    check("$n is registrable", Expiry::registrable("www.$n"), $n);
    $w = Expiry::readWhois($pknic($n, '2099-10-18'));
    check("$n active", [$w['state'], gmdate('Y-m-d', $w['expires'])], ['active', '2099-10-18']);
    check("$n expired", Expiry::readWhois($pknic($n, '2026-01-02'))['state'], 'expired');
}
check('whois redemption', Expiry::readWhois("Registry Expiry Date: 2099-01-01T00:00:00Z\nDomain Status: redemptionPeriod https://icann.org/epp#redemptionPeriod\n")['state'], 'deleting');

$opt = ['bootstrap' => 'https://127.0.0.1:' . ($base + 1) . '/dns.json', 'iana' => '127.0.0.1', 'whois_port' => $base + 2, 'verify' => false];
$x = new Expiry("$dir/cache.json", $opt);
$names = ['active.com', 'expired.com', 'redemption.com', 'unpaid.com', 'paid.com', 'unsure.com', 'copied.com', 'gone.com', 'old.com.pk', 'fine.pk', 'nodate.pk', 'free.pk', 'some.zz', 'busy.com'];
$r = $x->lookup($names);
check('states', array_map(function ($v) {
    return $v['state'];
}, $r), array_combine($names, ['active', 'expired', 'deleting', 'expired', 'active', 'autorenew', 'autorenew', 'none', 'expired', 'active', 'unknown', 'none', 'unknown', 'unknown']));
check('registrar date used', gmdate('Y-m-d', $r['unpaid.com']['expires']), gmdate('Y-m-d', time() - 5 * 86400));
$hits = count(file("$dir/hits"));
$again = (new Expiry("$dir/cache.json", $opt))->lookup(['active.com', 'expired.com', 'old.com.pk']);
check('cache is used', [count(file("$dir/hits")), $again['expired.com']], [$hits, $r['expired.com']]);
$dead = new Expiry("$dir/other.json", ['bootstrap' => 'https://127.0.0.1:1/', 'iana' => '127.0.0.1', 'whois_port' => 1, 'verify' => false]);
check('registries unreachable', $dead->lookup(['active.com'])['active.com']['state'], 'unknown');

check('expired outranks ok', Checker::applyExpiry($r['expired.com'], 'ok', '', 'ok')[0], 'expired');
check('being deleted', Checker::applyExpiry($r['redemption.com'], 'error', 'x', 'nxdomain')[0], 'expired');
check('unknown changes nothing', Checker::applyExpiry($r['busy.com'], 'ok', '', 'ok'), ['ok', '']);
check('not registered', strpos(Checker::applyExpiry($r['gone.com'], 'error', 'x', 'nxdomain')[1], 'Not registered') === 0);
check('no false alarm while DNS works', Checker::applyExpiry($r['gone.com'], 'ok', '', 'ok'), ['ok', '']);
check('summary', Reports::summary([['status' => 'expired'], ['status' => 'ok']])['expired'], 1);

echo $fails ? "$fails of $count checks failed\n" : "All $count checks passed\n";
exit($fails ? 1 : 0);
