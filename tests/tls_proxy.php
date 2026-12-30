<?php
// TLS in front of the plain PHP test server: php tls_proxy.php LISTEN TARGET PEM
$ctx = stream_context_create(['ssl' => ['local_cert' => $argv[3], 'verify_peer' => false]]);
$s = stream_socket_server('tls://127.0.0.1:' . $argv[1], $n, $e, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
while (true) {
    $c = @stream_socket_accept($s, 3600);
    if (!$c) {
        continue;
    }
    $req = '';
    while (strpos($req, "\r\n\r\n") === false && ($x = fread($c, 8192)) !== false && $x !== '') {
        $req .= $x;
    }
    $t = stream_socket_client('tcp://127.0.0.1:' . $argv[2]);
    fwrite($t, str_replace("\r\n\r\n", "\r\nConnection: close\r\n\r\n", $req));
    fwrite($c, stream_get_contents($t));
    fclose($t);
    fclose($c);
}
