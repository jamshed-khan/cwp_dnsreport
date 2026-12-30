<?php
namespace CwpDnsReport;

/** Answers the requests of the module page. Every action is POST with a CSRF token. */
class Handler
{
    const TYPES = ['main', 'addon', 'subdomain'];
    const STEP_ACCOUNTS = 10;
    const STEP_DOMAINS = 100;
    const STEP_DOMAINS_EXPIRY = 25; // registries answer slowly

    private $cfg;
    private $reports;
    private $jobs;
    private $dnsPort;
    private $updater;
    private $expiry;

    public function __construct(Config $cfg, $dnsPort = 53, $updater = null, $expiry = null)
    {
        $this->cfg = $cfg;
        $this->reports = new Reports($cfg->dir('reports'));
        $this->jobs = new Reports($cfg->dir('jobs'));
        $this->dnsPort = $dnsPort;
        $this->expiry = $expiry;
        $this->updater = $updater ?: new Updater($cfg->dir());
    }

    /** @return array always has "ok" */
    public function run($method, array $in)
    {
        try {
            if ($method !== 'POST' || !is_string($in['csrf'] ?? null) || !hash_equals($this->cfg->csrf(), $in['csrf'])) {
                throw new UserError('Your session has changed. Reload the page and try again.');
            }
            $actions = ['ping', 'start', 'step', 'cancel', 'reports', 'report', 'csv', 'delete', 'settings', 'test', 'update_check', 'update_apply'];
            $do = $in['do'] ?? '';
            if (!in_array($do, $actions, true)) {
                throw new UserError('Unknown action.');
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close(); // a slow request must not block the rest of the panel
            }
            return ['ok' => true] + $this->$do($in);
        } catch (ApiError $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'code' => $e->apiCode];
        } catch (UserError $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        } catch (\Throwable $e) {
            error_log('dnsreport: ' . $e);
            return ['ok' => false, 'error' => 'Something went wrong. The details are in the CWP PHP error log.'];
        }
    }

    private function api()
    {
        return new CwpApi($this->cfg->get('host'), $this->cfg->get('port'), $this->cfg->get('token'));
    }

    private function ping(array $in)
    {
        return ['reports' => $this->reports->index()];
    }

    private function start(array $in)
    {
        $types = array_values(array_intersect(self::TYPES, (array) ($in['types'] ?? [])));
        if (!$types) {
            throw new UserError('Choose at least one kind of domain.');
        }
        $this->jobs->removeOlderThan(86400);
        $api = $this->api();
        $accounts = [];
        foreach ($api->accounts() as $a) {
            $reseller = $a['reseller'] ?? null;
            $accounts[] = [
                'username' => (string) $a['username'],
                'domain' => (string) $a['domain'],
                'ip' => (string) ($a['ip_address'] ?? ''),
                // CWP before 2.0.78 marks a reseller account with "1" in this field.
                'reseller' => !empty($a['is_reseller']) || $reseller === '1' ? 'Reseller' : (string) $reseller,
            ];
        }
        $id = Reports::newId();
        $this->jobs->save($id, [
            'created' => time(),
            'types' => $types,
            'expiry' => ($in['expiry'] ?? '') === '1',
            'ips' => $api->ips(),
            'accounts' => $accounts,
            'done' => 0,
            'rows' => [],
        ]);
        return ['job' => $id, 'total' => count($accounts)];
    }

    /** Checks the next few accounts, so that no single request runs for long. */
    private function step(array $in)
    {
        $id = $in['job'] ?? '';
        $job = $this->jobs->load($id);
        $total = count($job['accounts']);
        $onlyMain = $job['types'] === ['main'];
        $api = $this->api();
        $items = [];
        $wait = 0;
        $limit = empty($job['expiry']) ? self::STEP_DOMAINS : self::STEP_DOMAINS_EXPIRY;
        for ($n = 0; $job['done'] < $total && $n < self::STEP_ACCOUNTS && count($items) < $limit; $n++) {
            $acc = $job['accounts'][$job['done']];
            try {
                $domains = $onlyMain
                    ? [['domain' => $acc['domain'], 'type' => 'main']]
                    : $api->domains($acc['username']);
            } catch (ApiError $e) {
                if ($e->apiCode === 'rate_limited') {
                    $wait = $e->retryAfter;
                    break;
                }
                if ($e->apiCode !== 'account_not_found') {
                    throw $e;
                }
                $domains = []; // deleted while the check was running
            }
            foreach ($domains as $d) {
                if (in_array($d['type'], $job['types'], true) && (string) $d['domain'] !== '') {
                    $items[] = [
                        'username' => $acc['username'],
                        'reseller' => $acc['reseller'],
                        'ip' => $acc['ip'],
                        'domain' => (string) $d['domain'],
                        'type' => $d['type'],
                    ];
                }
            }
            $job['done']++;
        }
        if ($items) {
            $checker = new Checker(
                new Resolver($this->cfg->get('resolvers'), 2.0, $this->dnsPort),
                $job['ips'],
                $this->cfg->get('extra_ips'),
                !empty($job['expiry']) ? ($this->expiry ?: new Expiry($this->cfg->dir('expiry.json'))) : null
            );
            $job['rows'] = array_merge($job['rows'], $checker->check($items));
        }
        if ($job['done'] < $total) {
            $this->jobs->save($id, $job);
            return ['finished' => false, 'done' => $job['done'], 'total' => $total, 'domains' => count($job['rows']), 'wait' => $wait];
        }
        $report = [
            'created' => $job['created'],
            'types' => $job['types'],
            'expiry' => !empty($job['expiry']),
            'summary' => Reports::summary($job['rows']),
            'rows' => $job['rows'],
        ];
        $this->reports->save($id, $report);
        $this->jobs->delete($id);
        return ['finished' => true, 'done' => $total, 'total' => $total, 'domains' => count($job['rows']), 'report' => $id];
    }

    private function cancel(array $in)
    {
        $this->jobs->delete($in['job'] ?? '');
        return [];
    }

    private function reports(array $in)
    {
        return ['reports' => $this->reports->index()];
    }

    private function report(array $in)
    {
        return ['id' => $in['id'] ?? '', 'report' => $this->reports->load($in['id'] ?? '')];
    }

    private function csv(array $in)
    {
        $id = $in['id'] ?? '';
        return ['name' => 'dns-report-' . $id . '.csv', 'csv' => Reports::csv($this->reports->load($id))];
    }

    private function delete(array $in)
    {
        $this->reports->delete($in['id'] ?? '');
        return ['reports' => $this->reports->index()];
    }

    private function settings(array $in)
    {
        $this->cfg->update($in);
        return ['settings' => $this->cfg->publicView()];
    }

    private function update_check(array $in)
    {
        return $this->updater->check(($in['force'] ?? '') === '1');
    }

    private function update_apply(array $in)
    {
        return ['version' => $this->updater->apply()];
    }

    /** Checks the saved token and names any scope that is missing. */
    private function test(array $in)
    {
        $api = $this->api();
        $self = $api->self();
        $missing = [];
        foreach (['accounts', 'domains', 'server'] as $area) {
            $good = [$area . ':read', $area . ':write', $area . ':*', '*'];
            if (!array_intersect($good, (array) ($self['scopes'] ?? []))) {
                $missing[] = $area . ':read';
            }
        }
        if ($missing) {
            throw new UserError('The token works, but these permissions are missing: ' . implode(', ', $missing) . '.');
        }
        $s = $api->server();
        return [
            'server' => (string) ($s['hostname'] ?? ''),
            'version' => (string) ($s['cwp_version'] ?? ''),
            'accounts' => (int) ($s['accounts'] ?? 0),
            'expires' => $self['expires'] ?? null,
            'owner' => (string) ($self['owner'] ?? ''),
        ];
    }
}
