<?php
namespace CwpDnsReport;

/** Settings stored in a root-only file outside the web root and outside the module folder. */
class Config
{
    const VERSION = '2.3.0';

    private $dir;
    private $data;

    public function __construct($dir = null)
    {
        $this->dir = $dir ?: '/usr/local/cwp/.conf/dnsreport';
        foreach ([$this->dir, $this->dir . '/reports', $this->dir . '/jobs'] as $d) {
            if (!is_dir($d) && !@mkdir($d, 0700, true) && !is_dir($d)) {
                throw new \RuntimeException('Cannot create the data folder ' . $d);
            }
        }
        $raw = @file_get_contents($this->file());
        $saved = $raw ? json_decode($raw, true) : [];
        $this->data = array_merge([
            'host' => '127.0.0.1',
            'port' => 2304,
            'token' => '',
            'resolvers' => ['1.1.1.1', '8.8.8.8'],
            'extra_ips' => [],
            'secret' => '',
        ], is_array($saved) ? $saved : []);
        if ($this->data['secret'] === '') {
            $this->data['secret'] = bin2hex(random_bytes(32));
            $this->save();
        }
    }

    private function file()
    {
        return $this->dir . '/config.json';
    }

    public function dir($sub = '')
    {
        return $this->dir . ($sub === '' ? '' : '/' . $sub);
    }

    public function get($key)
    {
        return $this->data[$key];
    }

    public function save()
    {
        self::writeFile($this->file(), json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /** Atomic write, readable by root only. */
    public static function writeFile($path, $content)
    {
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $old = umask(0077);
        $ok = $content !== false && @file_put_contents($tmp, $content) !== false && @rename($tmp, $path);
        umask($old);
        if (!$ok) {
            @unlink($tmp);
            throw new \RuntimeException('Cannot write ' . $path);
        }
    }

    /** Validates and stores the values of the Settings form. An empty token keeps the current one. */
    public function update(array $in)
    {
        $host = strtolower(trim((string) ($in['host'] ?? '')));
        if (!filter_var($host, FILTER_VALIDATE_IP) && !preg_match('/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $host)) {
            throw new UserError('API host must be a hostname or an IP address.');
        }
        $port = (int) ($in['port'] ?? 0);
        if ($port < 1 || $port > 65535) {
            throw new UserError('API port must be between 1 and 65535.');
        }
        $resolvers = self::ipList($in['resolvers'] ?? '', 'DNS resolvers');
        if (!$resolvers) {
            throw new UserError('Enter at least one DNS resolver.');
        }
        $extra = self::ipList($in['extra_ips'] ?? '', 'Extra IP addresses');
        $token = trim((string) ($in['token'] ?? ''));
        if ($token !== '') {
            if (!self::isToken($token)) {
                throw new UserError('That does not look like an API v2 token. Tokens start with cwp2_.');
            }
            $this->data['token'] = $token;
        } elseif ($host !== $this->data['host'] && $this->data['token'] !== '') {
            // Never send a stored token to a different server.
            throw new UserError('Enter the token again when you change the API host.');
        }
        $this->data['host'] = $host;
        $this->data['port'] = $port;
        $this->data['resolvers'] = $resolvers;
        $this->data['extra_ips'] = $extra;
        $this->save();
    }

    public static function isToken($t)
    {
        return (bool) preg_match('/^cwp2_[0-9a-f]{12}_[A-Za-z0-9]{20,64}$/D', $t);
    }

    private static function ipList($text, $label)
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', (string) $text, -1, PREG_SPLIT_NO_EMPTY) as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                throw new UserError($label . ': "' . $ip . '" is not an IP address.');
            }
            $out[$ip] = $ip;
        }
        return array_values($out);
    }

    /** What the browser may see: never the token itself. */
    public function publicView()
    {
        $t = $this->data['token'];
        return [
            'host' => $this->data['host'],
            'port' => $this->data['port'],
            'resolvers' => implode(', ', $this->data['resolvers']),
            'extra_ips' => implode(', ', $this->data['extra_ips']),
            'token_set' => $t !== '',
            'token_hint' => $t === '' ? '' : substr($t, 0, 18) . '…',
        ];
    }

    public function csrf()
    {
        return hash_hmac('sha256', 'dnsreport|' . session_id(), $this->data['secret']);
    }
}

/** An error whose text is meant for the person using the module. */
class UserError extends \RuntimeException
{
}
