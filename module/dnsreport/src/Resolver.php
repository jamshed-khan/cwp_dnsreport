<?php
namespace CwpDnsReport;

/**
 * Small parallel DNS client over UDP.
 *
 * It asks public resolvers directly, so /etc/hosts and the zones hosted on this
 * server cannot hide a problem that the rest of the internet sees.
 */
class Resolver
{
    const TYPES = ['A' => 1, 'NS' => 2, 'CNAME' => 5, 'MX' => 15, 'AAAA' => 28];
    const PARALLEL = 60;

    private $servers;
    private $timeout;
    private $port;

    public function __construct(array $servers, $timeout = 2.0, $port = 53)
    {
        $this->servers = array_values($servers);
        $this->timeout = $timeout;
        $this->port = $port;
    }

    /**
     * @param array $questions list of [name, type]
     * @return array "name|TYPE" => ['rcode' => 'ok'|'nxdomain'|'error'|'timeout', 'values' => [...]]
     */
    public function lookup(array $questions)
    {
        $results = [];
        $pending = [];
        foreach ($questions as $q) {
            $key = $q[0] . '|' . $q[1];
            if (self::validName($q[0])) {
                $results[$key] = ['rcode' => 'timeout', 'values' => []];
                $pending[$key] = $q;
            } else {
                $results[$key] = ['rcode' => 'error', 'values' => []];
            }
        }
        // Two rounds over the resolvers: a lost packet or a failing resolver gets another chance.
        $rounds = max(2, count($this->servers));
        for ($i = 0; $i < $rounds && $pending; $i++) {
            $server = $this->servers[$i % count($this->servers)];
            foreach (array_chunk($pending, self::PARALLEL, true) as $chunk) {
                foreach ($this->batch($server, $chunk) as $key => $r) {
                    $results[$key] = $r;
                    if ($r['rcode'] !== 'error') {
                        unset($pending[$key]);
                    }
                }
            }
        }
        return $results;
    }

    private function batch($server, array $questions)
    {
        $addr = strpos($server, ':') !== false ? '[' . $server . ']' : $server;
        $socks = [];
        $meta = [];
        foreach ($questions as $key => $q) {
            // One connected socket per question: random source port, and only this resolver can answer.
            $s = @stream_socket_client('udp://' . $addr . ':' . $this->port, $en, $es, 1);
            if (!$s) {
                continue;
            }
            stream_set_blocking($s, false);
            $id = random_int(0, 65535);
            @fwrite($s, pack('n6', $id, 0x0100, 1, 0, 0, 0) . self::encodeName($q[0]) . pack('n2', self::TYPES[$q[1]], 1));
            $socks[(int) $s] = $s;
            $meta[(int) $s] = [$key, $id, $q];
        }
        $out = [];
        $end = microtime(true) + $this->timeout;
        while ($socks && ($left = $end - microtime(true)) > 0) {
            $r = array_values($socks);
            $w = $e = null;
            if (!@stream_select($r, $w, $e, 0, (int) min(250000, $left * 1000000))) {
                continue;
            }
            foreach ($r as $s) {
                $n = (int) $s;
                $data = @fread($s, 4096);
                if ($data === false || $data === '') {
                    if (feof($s)) {
                        unset($socks[$n]);
                    }
                    continue;
                }
                list($key, $id, $q) = $meta[$n];
                $parsed = self::parse($data, $id, $q[0], $q[1]);
                if ($parsed !== null) {
                    $out[$key] = $parsed;
                    fclose($s);
                    unset($socks[$n]);
                }
            }
        }
        foreach ($socks as $s) {
            fclose($s);
        }
        return $out;
    }

    public static function validName($name)
    {
        return strlen($name) <= 253 && preg_match('/^([a-z0-9_*]([a-z0-9_-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/iD', $name);
    }

    public static function encodeName($name)
    {
        $o = '';
        foreach (explode('.', rtrim($name, '.')) as $label) {
            $o .= chr(strlen($label)) . $label;
        }
        return $o . "\0";
    }

    /** Null when the packet is not the answer to this question. */
    public static function parse($d, $id, $name, $type)
    {
        if (strlen($d) < 12) {
            return null;
        }
        $h = unpack('nid/nflags/nqd/nan', $d);
        if ($h['id'] !== $id || !($h['flags'] & 0x8000) || $h['qd'] !== 1) {
            return null;
        }
        $o = 12;
        $qname = self::readName($d, $o);
        if ($qname === null || strcasecmp($qname, $name) !== 0 || strlen($d) < $o + 4) {
            return null;
        }
        if (unpack('n', substr($d, $o, 2))[1] !== self::TYPES[$type]) {
            return null;
        }
        $o += 4;
        $rcode = $h['flags'] & 15;
        if ($rcode === 3) {
            return ['rcode' => 'nxdomain', 'values' => []];
        }
        if ($rcode !== 0) {
            return ['rcode' => 'error', 'values' => []];
        }
        $values = [];
        for ($i = 0; $i < $h['an']; $i++) {
            if (self::readName($d, $o) === null || strlen($d) < $o + 10) {
                break; // truncated answer: keep what arrived
            }
            $rr = unpack('ntype/nclass/Nttl/nlen', substr($d, $o, 10));
            $o += 10;
            if (strlen($d) < $o + $rr['len']) {
                break;
            }
            if ($rr['type'] === self::TYPES[$type]) {
                $v = self::readValue($d, $o, $rr['len'], $type);
                if ($v !== null) {
                    $values[] = $v;
                }
            }
            $o += $rr['len'];
        }
        $values = array_values(array_unique($values));
        sort($values, SORT_NATURAL);
        return ['rcode' => 'ok', 'values' => $values];
    }

    private static function readValue($d, $o, $len, $type)
    {
        if ($type === 'A') {
            return $len === 4 ? inet_ntop(substr($d, $o, 4)) : null;
        }
        if ($type === 'AAAA') {
            return $len === 16 ? inet_ntop(substr($d, $o, 16)) : null;
        }
        if ($type === 'MX') {
            if ($len < 3) {
                return null;
            }
            $prio = unpack('n', substr($d, $o, 2))[1];
            $o += 2;
            $n = self::readName($d, $o);
            return $n === null ? null : $prio . ' ' . ($n === '' ? '.' : strtolower($n));
        }
        $n = self::readName($d, $o);
        return $n === null ? null : strtolower($n);
    }

    /** Reads a possibly compressed name and moves $o behind it. */
    private static function readName($d, &$o)
    {
        $labels = [];
        $pos = $o;
        $jumped = false;
        for ($guard = 0; $guard < 128; $guard++) {
            if ($pos >= strlen($d)) {
                return null;
            }
            $len = ord($d[$pos]);
            if ($len === 0) {
                if (!$jumped) {
                    $o = $pos + 1;
                }
                return implode('.', $labels);
            }
            if (($len & 0xC0) === 0xC0) {
                if ($pos + 1 >= strlen($d)) {
                    return null;
                }
                if (!$jumped) {
                    $o = $pos + 2;
                }
                $jumped = true;
                $pos = (($len & 0x3F) << 8) | ord($d[$pos + 1]);
                continue;
            }
            if ($len > 63 || $pos + 1 + $len > strlen($d)) {
                return null;
            }
            $labels[] = substr($d, $pos + 1, $len);
            $pos += 1 + $len;
        }
        return null;
    }
}
