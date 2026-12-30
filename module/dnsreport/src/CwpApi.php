<?php
namespace CwpDnsReport;

/** Read-only client for CWP API v2 (https://SERVER:2304/v2/). */
class CwpApi
{
    private $host;
    private $port;
    private $token;

    public function __construct($host, $port, $token)
    {
        $this->host = $host;
        $this->port = (int) $port;
        $this->token = $token;
    }

    /** One GET request. Returns the decoded body: data, and meta for lists. */
    public function get($path, array $query = [])
    {
        if ($this->token === '') {
            throw new ApiError('No API token is saved yet. Add one in Settings.', 'no_token');
        }
        $host = strpos($this->host, ':') !== false ? '[' . $this->host . ']' : $this->host;
        $url = 'https://' . $host . ':' . $this->port . '/v2/' . ltrim($path, '/');
        if ($query) {
            $url .= '?' . http_build_query($query);
        }
        $headers = [];
        // The certificate is issued for the hostname, so it cannot match a loopback address.
        // Loopback traffic never leaves the server; every other host is verified.
        $local = in_array($this->host, ['127.0.0.1', '::1', 'localhost'], true);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => !$local,
            CURLOPT_SSL_VERIFYHOST => $local ? 0 : 2,
            CURLOPT_USERAGENT => 'cwp-dnsreport/' . Config::VERSION,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $this->token],
            CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$headers) {
                $p = explode(':', $line, 2);
                if (count($p) === 2) {
                    $headers[strtolower(trim($p[0]))] = trim($p[1]);
                }
                return strlen($line);
            },
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        unset($ch);

        if ($body === false) {
            throw new ApiError('Cannot reach the CWP API at ' . $host . ':' . $this->port . ' (' . $err . ').', 'unreachable');
        }
        $json = json_decode($body, true);
        if ($status === 200 && is_array($json) && array_key_exists('data', $json)) {
            return $json;
        }
        $code = is_array($json) && isset($json['code']) ? (string) $json['code'] : 'http_' . $status;
        $detail = is_array($json) && isset($json['detail']) ? (string) $json['detail'] : 'HTTP status ' . $status;
        $hints = [
            'http_404' => 'API v2 is not set up on this server. Run /scripts/cwp_api2_setup as root.',
            'unauthenticated' => 'The API token is not valid. Create a new one and save it in Settings.',
            'invalid_token' => 'The API token is not valid. Create a new one and save it in Settings.',
            'token_disabled' => 'The API token was revoked. Create a new one and save it in Settings.',
            'token_expired' => 'The API token has expired. Create a new one and save it in Settings.',
            'rate_limited' => 'The API rate limit was reached.',
        ];
        $retry = isset($headers['retry-after']) ? max(1, min(120, (int) $headers['retry-after'])) : 5;
        throw new ApiError($hints[$code] ?? 'CWP API: ' . $detail, $code, $retry);
    }

    /** Every page of a list endpoint. */
    public function all($path, array $query = [])
    {
        $out = [];
        $page = 1;
        do {
            $r = $this->get($path, $query + ['page' => $page, 'per_page' => 200]);
            $out = array_merge($out, (array) $r['data']);
            $pages = (int) ($r['meta']['pagination']['total_pages'] ?? 1);
        } while ($page++ < $pages);
        return $out;
    }

    public function accounts()
    {
        return $this->all('accounts');
    }

    public function domains($username)
    {
        return (array) $this->get('accounts/' . rawurlencode($username) . '/domains')['data'];
    }

    /** Addresses of the server. A reseller token may not read them, so that gives an empty list. */
    public function ips()
    {
        try {
            return array_values(array_filter(array_column((array) $this->get('ips')['data'], 'ip')));
        } catch (ApiError $e) {
            if ($e->apiCode === 'root_only') {
                return [];
            }
            throw $e;
        }
    }

    public function self()
    {
        return (array) $this->get('tokens/self')['data'];
    }

    public function server()
    {
        return (array) $this->get('server')['data'];
    }
}

class ApiError extends UserError
{
    public $apiCode;
    public $retryAfter;

    public function __construct($message, $apiCode, $retryAfter = 0)
    {
        parent::__construct($message);
        $this->apiCode = $apiCode;
        $this->retryAfter = $retryAfter;
    }
}
