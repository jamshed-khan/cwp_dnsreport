<?php
// Mock DNS server: php mock_dns.php PORT
require __DIR__ . '/../module/dnsreport/bootstrap.php';
use CwpDnsReport\Resolver;
$zone = [
    'good.test|A' => ['203.0.113.10'], 'good.test|AAAA' => ['2001:db8::10'],
    'good.test|NS' => ['ns1.good.test', 'ns2.good.test'], 'good.test|MX' => ['10 mail.good.test'],
    'moved.test|A' => ['198.51.100.7'], 'proxied.test|A' => ['104.21.5.6', '172.67.1.2'],
    'second-ip.test|A' => ['203.0.113.11'], 'shop.good.test|A' => ['203.0.113.10', '198.51.100.7'],
    'v6.good.test|A' => ['203.0.113.10'], 'v6.good.test|AAAA' => ['2001:db8:ffff::1'],
];
$s = stream_socket_server('udp://127.0.0.1:' . $argv[1], $n, $e, STREAM_SERVER_BIND);
$dropped = [];
while (true) {
    $p = stream_socket_recvfrom($s, 1500, 0, $peer);
    $o = 12;
    $labels = [];
    while (($l = ord($p[$o])) !== 0) {
        $labels[] = substr($p, $o + 1, $l);
        $o += $l + 1;
    }
    $name = implode('.', $labels);
    $qtype = unpack('n', substr($p, $o + 1, 2))[1];
    $type = array_search($qtype, Resolver::TYPES, true);
    $key = "$name|$type";
    if ($name === 'bulk7.test' && empty($dropped[$key])) {
        $dropped[$key] = true; // first packet is lost, the retry must succeed
        continue;
    }
    if ($name === 'silent.test') {
        continue;
    }
    if (strpos($name, 'bulk') === 0 && $type === 'A') {
        $zone[$key] = ['203.0.113.10'];
    }
    $known = strpos($name, 'bulk') === 0 || (bool) array_filter(array_keys($zone), function ($k) use ($name) {
        return strpos($k, "$name|") === 0;
    });
    $ans = '';
    $c = 0;
    if ($known && ($type === 'A' || $type === 'AAAA') && $name === 'good.test') {
        // an unrelated record first, as with a CNAME chain
        $rd = Resolver::encodeName('alias.test');
        $ans .= "\xc0\x0c" . pack('nnNn', 5, 1, 60, strlen($rd)) . $rd;
        $c++;
    }
    foreach ($zone[$key] ?? [] as $v) {
        if ($type === 'A' || $type === 'AAAA') {
            $rd = inet_pton($v);
        } elseif ($type === 'MX') {
            list($pr, $h) = explode(' ', $v);
            $rd = pack('n', $pr) . Resolver::encodeName($h);
        } else {
            $rd = chr(3) . substr($v, 0, 3) . "\xc0\x0c"; // compressed: "ns1" + pointer to the question
        }
        $ans .= "\xc0\x0c" . pack('nnNn', $qtype, 1, 60, strlen($rd)) . $rd;
        $c++;
    }
    stream_socket_sendto($s, substr($p, 0, 2) . pack('n5', $known ? 0x8180 : 0x8183, 1, $c, 0, 0) . substr($p, 12, $o + 5 - 12) . $ans, 0, $peer);
}
