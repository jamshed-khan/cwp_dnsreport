<?php
namespace CwpDnsReport;

/** Compares public DNS with the addresses that CWP has for each account. */
class Checker
{
    /** Published at https://www.cloudflare.com/ips/ */
    const CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    private $resolver;
    private $serverIps;
    private $extraIps;
    private $expiry;

    public function __construct(Resolver $resolver, array $serverIps, array $extraIps, $expiry = null)
    {
        $this->resolver = $resolver;
        $this->expiry = $expiry;
        $this->serverIps = array_map([self::class, 'norm'], $serverIps);
        $this->extraIps = array_map([self::class, 'norm'], $extraIps);
    }

    /**
     * @param array $items list of [username, reseller, ip, domain, type]
     * @return array report rows
     */
    public function check(array $items)
    {
        $questions = [];
        foreach ($items as &$it) {
            $it['ascii'] = self::ascii($it['domain']);
            $questions[] = [$it['ascii'], 'A'];
            $questions[] = [$it['ascii'], 'AAAA'];
            if ($it['type'] !== 'subdomain') {
                $questions[] = [$it['ascii'], 'NS'];
                $questions[] = [$it['ascii'], 'MX'];
            }
        }
        unset($it);
        $dns = $this->resolver->lookup($questions);
        $names = array_map([Expiry::class, 'registrable'], array_column($items, 'ascii'));
        $expiry = $this->expiry ? $this->expiry->lookup($names) : [];
        $none = ['rcode' => 'ok', 'values' => []];
        $rows = [];
        foreach ($items as $it) {
            $n = $it['ascii'];
            $a = $dns[$n . '|A'];
            $aaaa = $dns[$n . '|AAAA'];
            list($status, $note) = $this->judge($it['ip'], $a, $aaaa);
            $reg = $expiry[Expiry::registrable($n)] ?? ['state' => 'unknown', 'expires' => null];
            list($status, $note) = self::applyExpiry($reg, $status, $note, $a['rcode']);
            $rows[] = [
                'username' => $it['username'],
                'reseller' => $it['reseller'],
                'domain' => $it['domain'],
                'type' => $it['type'],
                'ip' => $it['ip'],
                'a' => $a['values'],
                'aaaa' => $aaaa['values'],
                'ns' => ($dns[$n . '|NS'] ?? $none)['values'],
                'mx' => ($dns[$n . '|MX'] ?? $none)['values'],
                'expires' => $reg['expires'] ? gmdate('Y-m-d', $reg['expires']) : '',
                'status' => $status,
                'note' => $note,
            ];
        }
        return $rows;
    }

    /** An expired registration outranks the DNS result, because old records can keep working for weeks. */
    public static function applyExpiry(array $reg, $status, $note, $rcode)
    {
        if ($reg['state'] === 'expired') {
            return ['expired', 'Registration expired on ' . gmdate('j M Y', $reg['expires'])];
        }
        if ($reg['state'] === 'deleting') {
            return ['expired', 'Registration expired, and the registry is about to delete it'];
        }
        if ($reg['state'] === 'none' && $rcode === 'nxdomain') {
            return [$status, 'Not registered. It may have expired and been deleted'];
        }
        if ($reg['state'] === 'autorenew' && $note === '') {
            return [$status, 'The registry renewed this domain automatically. Check that the renewal was paid'];
        }
        return [$status, $note];
    }

    /** @return array [status, note]; status is ok, proxied, warning, error or unknown */
    public function judge($accountIp, array $a, array $aaaa)
    {
        if ($a['rcode'] === 'timeout' || $a['rcode'] === 'error') {
            return ['unknown', $a['rcode'] === 'timeout' ? 'No answer from the DNS resolvers' : 'The DNS lookup failed'];
        }
        if ($a['rcode'] === 'nxdomain') {
            return ['error', 'Domain does not exist in public DNS'];
        }
        $server = array_merge($this->serverIps, $this->extraIps);
        $ip = self::norm($accountIp);
        $v6Elsewhere = array_filter($aaaa['values'], function ($v) use ($server) {
            return !in_array(self::norm($v), $server, true) && !self::isCloudflare($v);
        });
        if (!$a['values']) {
            if ($aaaa['values'] && !$v6Elsewhere) {
                return ['warning', 'Only an IPv6 address, no A record'];
            }
            return ['error', 'No A record'];
        }

        $expected = $ip === '' ? $server : array_merge([$ip], $this->extraIps);
        $match = $cf = $onServer = 0;
        foreach ($a['values'] as $v) {
            $v = self::norm($v);
            if (in_array($v, $expected, true)) {
                $match++;
            } elseif (self::isCloudflare($v)) {
                $cf++;
            } elseif (in_array($v, $server, true)) {
                $onServer++;
            }
        }
        $n = count($a['values']);
        if ($match === $n) {
            return $v6Elsewhere
                ? ['warning', 'IPv4 is correct, but the AAAA record points to another server']
                : ['ok', ''];
        }
        if ($cf === $n) {
            return ['proxied', 'Behind Cloudflare, the origin address is hidden'];
        }
        if ($match + $onServer === $n) {
            return ['warning', 'Points to this server, but not to the IP of the account'];
        }
        if ($match + $onServer > 0) {
            return ['warning', 'Only some of the A records point to this server'];
        }
        if ($ip !== '' && !$this->extraIps && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return ['error', 'Points elsewhere. The account IP is private: if this server is behind NAT, add its public IP in Settings'];
        }
        return ['error', 'Points to another server'];
    }

    public static function isCloudflare($ip)
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach (self::CLOUDFLARE as $cidr) {
            list($net, $bits) = explode('/', $cidr);
            $netBin = inet_pton($net);
            if (strlen($netBin) !== strlen($bin)) {
                continue;
            }
            $bytes = intdiv((int) $bits, 8);
            $rest = (int) $bits % 8;
            if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
                continue;
            }
            if ($rest === 0 || (ord($bin[$bytes]) >> (8 - $rest)) === (ord($netBin[$bytes]) >> (8 - $rest))) {
                return true;
            }
        }
        return false;
    }

    private static function norm($ip)
    {
        $b = @inet_pton((string) $ip);
        return $b === false ? '' : inet_ntop($b);
    }

    private static function ascii($domain)
    {
        $d = strtolower(rtrim(trim($domain), '.'));
        if (preg_match('/[^\x00-\x7f]/', $d) && function_exists('idn_to_ascii')) {
            $x = idn_to_ascii($d, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            return $x === false ? $d : $x;
        }
        return $d;
    }
}
