<?php
namespace CwpDnsReport;

/**
 * Finds out whether a domain registration has expired.
 *
 * RDAP (the registries' JSON service) is asked first, WHOIS for the endings without
 * RDAP, such as .pk. Answers are cached, because registries limit how often they can be asked.
 */
class Expiry
{
    const PARALLEL = 5;
    const BUDGET = 25; // seconds for one lookup() call

    /** Second-level labels under which country registries sell names, as in example.com.pk */
    const SECOND_LEVEL = ['com', 'net', 'org', 'edu', 'gov', 'gob', 'gouv', 'mil', 'co', 'ac', 'ne', 'or', 'go', 'nom', 'info', 'biz', 'web', 'sch', 'id', 'me', 'ltd', 'plc', 'firm', 'gen', 'ind', 'fam', 'gok', 'gop', 'gos', 'gog', 'gon', 'res'];
    const PRIVATE_ZONES = ['uk.com', 'us.com', 'eu.com', 'de.com', 'gb.net', 'uk.net', 'co.com', 'za.com', 'in.net', 'ru.com', 'sa.com', 'br.com', 'cn.com', 'jpn.com'];

    private $file;
    private $opt;
    private $cache;
    private $end;

    /** The options exist for the tests. */
    public function __construct($file, array $opt = [])
    {
        $this->file = $file;
        $this->opt = $opt + [
            'bootstrap' => 'https://data.iana.org/rdap/dns.json',
            'iana' => 'whois.iana.org',
            'whois_port' => 43,
            'verify' => true,
            'timeout' => 8,
        ];
        $c = json_decode((string) @file_get_contents($file), true);
        $this->cache = (is_array($c) ? $c : []) + ['domains' => [], 'rdap' => [], 'rdap_at' => 0, 'whois' => []];
    }

    /** The name that is registered: shop.example.com.pk gives example.com.pk */
    public static function registrable($host)
    {
        $l = explode('.', strtolower($host));
        $n = count($l);
        if ($n < 3) {
            return implode('.', $l);
        }
        $two = $l[$n - 2] . '.' . $l[$n - 1];
        $deep = (strlen($l[$n - 1]) === 2 && in_array($l[$n - 2], self::SECOND_LEVEL, true)) || in_array($two, self::PRIVATE_ZONES, true);
        return $deep ? $l[$n - 3] . '.' . $two : $two;
    }

    /**
     * @param array $domains registrable names
     * @return array name => ['state' => ..., 'expires' => timestamp or null]
     *   active, expired, deleting (expired, and the registry is removing it),
     *   autorenew (the registry added a year by itself), none (not registered), unknown
     */
    public function lookup(array $domains)
    {
        $this->end = microtime(true) + self::BUDGET;
        $out = $rdap = $whois = [];
        foreach (array_unique($domains) as $d) {
            $c = $this->cache['domains'][$d] ?? null;
            if ($c && $c['until'] > time()) {
                $out[$d] = ['state' => $c['state'], 'expires' => $c['expires']];
                continue;
            }
            $out[$d] = ['state' => 'unknown', 'expires' => null];
            if (!Resolver::validName($d)) {
                continue;
            }
            $base = $this->rdapBase(substr(strrchr($d, '.'), 1));
            if ($base) {
                $rdap[$d] = $base . 'domain/' . $d;
            } else {
                $whois[] = $d;
            }
        }

        $second = [];
        foreach ($this->http($rdap) as $d => $r) {
            if ($r['status'] === 404) {
                $out[$d] = ['state' => 'none', 'expires' => null];
            } elseif ($r['json']) {
                $out[$d] = self::readRdap($r['json']);
                $link = $out[$d]['state'] === 'autorenew' ? self::registrarLink($r['json']) : null;
                if ($link) {
                    $second[$d] = $link;
                }
            }
        }
        // The registry moved the date by itself: only the registrar knows whether the renewal was paid.
        foreach ($this->http($second) as $d => $r) {
            if (!$r['json']) {
                continue;
            }
            $own = self::rdapDate($r['json'], ['registrar expiration']);
            $date = $own === null ? self::rdapDate($r['json'], ['expiration']) : $own;
            if ($date !== null && $date < time()) {
                $out[$d] = ['state' => 'expired', 'expires' => $date];
            } elseif ($own !== null) {
                $out[$d] = ['state' => 'active', 'expires' => $own];
            } // a future plain "expiration" may only repeat the registry's date, so it proves nothing
        }
        foreach ($whois as $d) {
            $r = $this->whois($d);
            if ($r) {
                $out[$d] = $r;
            }
        }

        foreach ($out as $d => $r) {
            if ($r['state'] !== 'unknown' && ($this->cache['domains'][$d]['until'] ?? 0) <= time()) {
                $ttl = $r['state'] === 'active' ? 7 * 86400 : 6 * 3600;
                $until = time() + $ttl;
                if ($r['state'] === 'active' && $r['expires']) {
                    $until = max(time() + 3600, min($until, $r['expires'] + 60));
                }
                $this->cache['domains'][$d] = $r + ['until' => $until];
            }
        }
        $this->cache['domains'] = array_filter($this->cache['domains'], function ($c) {
            return $c['until'] > time();
        });
        Config::writeFile($this->file, json_encode($this->cache));
        return $out;
    }

    public static function readRdap(array $j)
    {
        $status = array_map(function ($s) {
            return strtolower(str_replace(' ', '', (string) $s));
        }, (array) ($j['status'] ?? []));
        $date = self::rdapDate($j, ['expiration']);
        return self::judge($status, $date);
    }

    private static function judge(array $status, $date)
    {
        if (array_intersect($status, ['redemptionperiod', 'pendingdelete', 'pendingrestore'])) {
            return ['state' => 'deleting', 'expires' => $date !== null && $date < time() ? $date : null];
        }
        if ($date === null) {
            return ['state' => 'unknown', 'expires' => null];
        }
        if ($date < time()) {
            return ['state' => 'expired', 'expires' => $date];
        }
        return ['state' => in_array('autorenewperiod', $status, true) ? 'autorenew' : 'active', 'expires' => $date];
    }

    private static function rdapDate(array $j, array $actions)
    {
        foreach ($actions as $a) {
            foreach ((array) ($j['events'] ?? []) as $e) {
                if (is_array($e) && strcasecmp((string) ($e['eventAction'] ?? ''), $a) === 0) {
                    return self::date((string) ($e['eventDate'] ?? ''));
                }
            }
        }
        return null;
    }

    private static function registrarLink(array $j)
    {
        foreach ((array) ($j['links'] ?? []) as $l) {
            $url = is_array($l) && ($l['rel'] ?? '') === 'related' ? (string) ($l['href'] ?? '') : '';
            if (preg_match('#^https://[a-z0-9.-]+(:\d+)?/#i', $url)) {
                return $url;
            }
        }
        return null;
    }

    /** Timestamp, or null when the format is unknown or ambiguous. */
    public static function date($s)
    {
        $s = trim($s);
        if (preg_match('/^(\d{4})[-.\/](\d{1,2})[-.\/](\d{1,2})(?:[T ](\d\d):(\d\d))?/', $s, $m)) {
            list($y, $mo, $d) = [$m[1], $m[2], $m[3]];
        } elseif (preg_match('/^(\d{4})(\d\d)(\d\d)\b/', $s, $m)) {
            list($y, $mo, $d) = [$m[1], $m[2], $m[3]];
            $m = [];
        } elseif (preg_match('/^(?:[a-z]{3},? )?(\d{1,2})[-. ]([a-z]{3})[a-z]*[-. ](\d{4})/i', $s, $m)) {
            $names = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
            list($y, $mo, $d) = [$m[3], $names[strtolower($m[2])] ?? 0, $m[1]];
            $m = [];
        } elseif (preg_match('/^(\d{1,2})[-.\/](\d{1,2})[-.\/](\d{4})/', $s, $m) && ($m[1] > 12 || $m[1] === $m[2])) {
            list($y, $mo, $d) = [$m[3], $m[2], $m[1]];
            $m = [];
        } else {
            return null;
        }
        if (!checkdate((int) $mo, (int) $d, (int) $y)) {
            return null;
        }
        // Without a time, count the whole last day as valid.
        return isset($m[4]) ? gmmktime((int) $m[4], (int) $m[5], 0, (int) $mo, (int) $d, (int) $y) : gmmktime(23, 59, 59, (int) $mo, (int) $d, (int) $y);
    }

    /** @return array|null */
    public static function readWhois($text)
    {
        if (preg_match('/^\W*(no match|not found|no data found|no entries found|domain not found|no object found)|status:\s*(free|available)\b|is available for registration/im', $text)) {
            return ['state' => 'none', 'expires' => null];
        }
        $status = [];
        if (preg_match_all('/^[ \t]*(?:domain )?(?:status|state):[ \t]*(\w[\w ]*)/im', $text, $m)) {
            foreach ($m[1] as $s) {
                $status[] = strtolower(preg_replace('/\s.*/', '', trim($s)));
            }
        }
        $date = null;
        if (preg_match('/^[ \t]*[\w .\/()-]*(?:expir|paid-till|valid until|renewal date)[\w .\/()-]*:[ \t]*(\S.*)$/im', $text, $m)) {
            $date = self::date($m[1]);
        }
        $r = self::judge($status, $date);
        return $r['state'] === 'unknown' ? null : $r;
    }

    // --- network ----------------------------------------------------------

    private function rdapBase($tld)
    {
        if ($this->cache['rdap_at'] < time() - 7 * 86400) {
            $r = $this->http(['x' => $this->opt['bootstrap']]);
            if (!empty($r['x']['json']['services'])) {
                $this->cache['rdap'] = [];
                foreach ($r['x']['json']['services'] as $s) {
                    foreach ((array) ($s[1] ?? []) as $url) {
                        if (strpos($url, 'https://') === 0) {
                            foreach ((array) $s[0] as $t) {
                                $this->cache['rdap'][$t] = rtrim($url, '/') . '/';
                            }
                            break;
                        }
                    }
                }
                $this->cache['rdap_at'] = time();
            } else {
                $this->cache['rdap_at'] = time() - 7 * 86400 + 600; // try again in ten minutes
            }
        }
        return $this->cache['rdap'][$tld] ?? null;
    }

    /** GETs several URLs, a few at a time. @return array key => ['status', 'json'] */
    private function http(array $urls)
    {
        $out = [];
        $busy = []; // hosts that asked us to slow down
        foreach (array_chunk($urls, self::PARALLEL, true) as $chunk) {
            if (microtime(true) > $this->end) {
                break;
            }
            $mh = curl_multi_init();
            $hs = [];
            foreach ($chunk as $k => $url) {
                if (isset($busy[parse_url($url, PHP_URL_HOST)])) {
                    continue;
                }
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS => 3,
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_TIMEOUT => $this->opt['timeout'],
                    CURLOPT_SSL_VERIFYPEER => $this->opt['verify'],
                    CURLOPT_SSL_VERIFYHOST => $this->opt['verify'] ? 2 : 0,
                    CURLOPT_USERAGENT => 'cwp-dnsreport/' . Config::VERSION,
                    CURLOPT_HTTPHEADER => ['Accept: application/rdap+json, application/json'],
                ]);
                curl_multi_add_handle($mh, $ch);
                $hs[$k] = $ch;
            }
            do {
                $st = curl_multi_exec($mh, $running);
                if ($running && curl_multi_select($mh, 0.5) === -1) {
                    usleep(20000);
                }
            } while ($running && $st === CURLM_OK);
            foreach ($hs as $k => $ch) {
                $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $json = $status === 200 ? json_decode((string) curl_multi_getcontent($ch), true) : null;
                $out[$k] = ['status' => $status, 'json' => is_array($json) ? $json : null];
                if ($status === 429) {
                    $busy[parse_url($chunk[$k], PHP_URL_HOST)] = true;
                }
                curl_multi_remove_handle($mh, $ch);
            }
            curl_multi_close($mh);
        }
        return $out;
    }

    private function whois($domain)
    {
        $tld = substr(strrchr($domain, '.'), 1);
        $w = $this->cache['whois'][$tld] ?? null;
        if (!$w || $w['until'] < time()) {
            $text = $this->ask($this->opt['iana'], $tld);
            if ($text === '') {
                return null;
            }
            $host = preg_match('/^whois:[ \t]*([a-z0-9.-]+)[ \t]*$/im', $text, $m) ? strtolower($m[1]) : '';
            $w = $this->cache['whois'][$tld] = ['host' => $host, 'until' => time() + 30 * 86400];
        }
        return $w['host'] === '' ? null : self::readWhois($this->ask($w['host'], $domain));
    }

    private function ask($host, $query)
    {
        $left = min($this->opt['timeout'], $this->end - microtime(true));
        if ($left <= 0) {
            return '';
        }
        $s = @stream_socket_client('tcp://' . $host . ':' . $this->opt['whois_port'], $en, $es, min(5, $left));
        if (!$s) {
            return '';
        }
        fwrite($s, $query . "\r\n");
        $stop = microtime(true) + $left;
        $text = '';
        while (!feof($s) && strlen($text) < 65536 && ($t = $stop - microtime(true)) > 0) {
            stream_set_timeout($s, (int) $t, (int) (fmod($t, 1) * 1000000));
            $text .= (string) fread($s, 8192);
        }
        fclose($s);
        return str_replace("\r", '', $text);
    }
}
