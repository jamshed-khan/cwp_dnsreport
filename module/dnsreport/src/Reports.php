<?php
namespace CwpDnsReport;

/** Reports and unfinished jobs, one JSON file each. */
class Reports
{
    const ID = '/^\d{8}-\d{6}-[0-9a-f]{6}$/D';

    private $dir;

    public function __construct($dir)
    {
        $this->dir = $dir;
    }

    public static function newId()
    {
        return date('Ymd-His') . '-' . bin2hex(random_bytes(3));
    }

    public function path($id)
    {
        if (!is_string($id) || !preg_match(self::ID, $id)) {
            throw new UserError('That report name is not valid.');
        }
        return $this->dir . '/' . $id . '.json';
    }

    public function save($id, array $data)
    {
        Config::writeFile($this->path($id), json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    public function load($id)
    {
        $raw = @file_get_contents($this->path($id));
        $d = $raw === false ? null : json_decode($raw, true);
        if (!is_array($d)) {
            throw new UserError('That report no longer exists.');
        }
        return $d;
    }

    public function delete($id)
    {
        $p = $this->path($id);
        if (is_file($p) && !@unlink($p)) {
            throw new UserError('The report could not be deleted.');
        }
    }

    /** Newest first, without the rows. */
    public function index()
    {
        $out = [];
        foreach (glob($this->dir . '/*.json') ?: [] as $f) {
            $id = basename($f, '.json');
            if (!preg_match(self::ID, $id)) {
                continue;
            }
            $d = json_decode((string) @file_get_contents($f), true);
            if (is_array($d)) {
                $out[] = ['id' => $id, 'created' => $d['created'], 'types' => $d['types'], 'summary' => $d['summary']];
            }
        }
        usort($out, function ($a, $b) {
            return strcmp($b['id'], $a['id']);
        });
        return $out;
    }

    public function removeOlderThan($seconds)
    {
        foreach (glob($this->dir . '/*.json') ?: [] as $f) {
            if ((int) @filemtime($f) < time() - $seconds) {
                @unlink($f);
            }
        }
    }

    public static function summary(array $rows)
    {
        $s = ['total' => count($rows), 'ok' => 0, 'proxied' => 0, 'warning' => 0, 'error' => 0, 'expired' => 0, 'unknown' => 0];
        foreach ($rows as $r) {
            $s[$r['status']]++;
        }
        return $s;
    }

    public static function csv(array $report)
    {
        $f = fopen('php://temp', 'r+');
        $put = function (array $line) use ($f) {
            // A leading =, +, - or @ would run as a formula in a spreadsheet.
            $line = array_map(function ($v) {
                return preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v;
            }, $line);
            fputcsv($f, $line, ',', '"', '\\');
        };
        $put(['Username', 'Reseller', 'Domain', 'Type', 'Account IP', 'A', 'AAAA', 'NS', 'MX', 'Expires', 'Status', 'Note']);
        foreach ($report['rows'] as $r) {
            $put([
                $r['username'], $r['reseller'], $r['domain'], $r['type'], $r['ip'],
                implode(' ', $r['a']), implode(' ', $r['aaaa']), implode(' ', $r['ns']), implode(', ', $r['mx']),
                $r['expires'] ?? '', $r['status'], $r['note'],
            ]);
        }
        rewind($f);
        return stream_get_contents($f);
    }
}
