<?php
// Mock registries. Web server router: RDAP. Command line: php mock_registry.php PORT gives WHOIS.
$day = 86400;
$iso = function ($days) use ($day) {
    return gmdate('Y-m-d\TH:i:s\Z', time() + $days * $day);
};
if (PHP_SAPI === 'cli-server') {
    file_put_contents(getenv('MOCK_DIR') . '/hits', $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND);
    $base = 'https://127.0.0.1:' . getenv('MOCK_TLS');
    $d = basename($_SERVER['REQUEST_URI']);
    $ev = function ($days, $action = 'expiration') use ($iso) {
        return ['events' => [['eventAction' => 'registration', 'eventDate' => '2009-07-23T05:17:57Z'], ['eventAction' => $action, 'eventDate' => $iso($days)]]];
    };
    $link = ['links' => [['rel' => 'self', 'href' => "$base/x"], ['rel' => 'related', 'href' => "$base/registrar/$d"]]];
    $all = [
        '/dns.json' => ['services' => [[['com', 'net'], ["$base/rdap/"]]]],
        '/rdap/domain/active.com' => $ev(200) + ['status' => ['client transfer prohibited']],
        '/rdap/domain/expired.com' => $ev(-3) + ['status' => ['active']],
        '/rdap/domain/redemption.com' => $ev(340) + ['status' => ['redemption period']],
        '/rdap/domain/unpaid.com' => $ev(360) + ['status' => ['auto renew period']] + $link,
        '/registrar/unpaid.com' => $ev(-5, 'registrar expiration'),
        '/rdap/domain/paid.com' => $ev(360) + ['status' => ['auto renew period']] + $link,
        '/registrar/paid.com' => $ev(360, 'registrar expiration'),
        '/rdap/domain/unsure.com' => $ev(360) + ['status' => ['auto renew period']],
        '/rdap/domain/copied.com' => $ev(360) + ['status' => ['auto renew period']] + $link,
        '/registrar/copied.com' => $ev(360),
    ];
    if (strpos($d, 'busy') === 0) {
        http_response_code(429);
    } elseif (isset($all[$_SERVER['REQUEST_URI']])) {
        header('Content-Type: application/rdap+json');
        echo json_encode($all[$_SERVER['REQUEST_URI']]);
    } else {
        http_response_code(404);
    }
    return;
}
$s = stream_socket_server('tcp://127.0.0.1:' . $argv[1]);
while (true) {
    $c = @stream_socket_accept($s, 3600);
    if (!$c) {
        continue;
    }
    $q = trim((string) fgets($c));
    $answers = [
        'pk' => "domain: PK\r\nwhois:        127.0.0.1\r\nstatus: ACTIVE\r\n",
        'zz' => "domain: ZZ\r\nstatus: ACTIVE\r\n",
        'old.com.pk' => "Domain: old.com.pk\r\nStatus: Domain is Registered\r\nCreate Date: 2004-05-17\r\nExpire Date: " . gmdate('Y-m-d', time() - 10 * $day) . "\r\n",
        'fine.pk' => "Domain: fine.pk\r\nCreation date: 2004-05-17\r\nExpiry Date: " . gmdate('d-M-Y', time() + 90 * $day) . "\r\nTerms: records that expire: see policy\r\n",
        'nodate.pk' => "Domain: nodate.pk\r\nStatus: active\r\n",
    ];
    fwrite($c, $answers[$q] ?? "Domain not found: $q\r\n");
    fclose($c);
}
