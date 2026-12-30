<?php
namespace CwpDnsReport;

/**
 * Updates the module from its GitHub repository.
 *
 * It works on the folder that install.sh was run from. An update is offered when
 * the version in the repository is higher than the installed one, and it runs only
 * after a click. Only the repository below is accepted as a source.
 */
class Updater
{
    const REPO = 'https://github.com/jamshed-khan/cwp_dnsreport';
    const BRANCH = 'main';
    const CACHE = 21600; // seconds between automatic checks

    private $dataDir;
    private $repo;

    public function __construct($dataDir, $repo = self::REPO)
    {
        $this->dataDir = $dataDir;
        $this->repo = $repo;
    }

    /** @return array available, latest, changes, error */
    public function check($force)
    {
        $file = $this->dataDir . '/update.json';
        $c = json_decode((string) @file_get_contents($file), true);
        if ($force || !is_array($c) || $c['checked'] < time() - self::CACHE) {
            $c = ['checked' => time(), 'latest' => '', 'changes' => '', 'error' => ''];
            try {
                $dir = $this->source();
                $this->fetch($dir);
                $c['latest'] = $this->remoteVersion($dir);
                $c['changes'] = self::changes($this->git($dir, ['show', 'FETCH_HEAD:CHANGELOG.md'])[1], Config::VERSION);
            } catch (UserError $e) {
                $c['error'] = $e->getMessage();
            }
            Config::writeFile($file, json_encode($c));
        }
        return [
            'available' => $c['latest'] !== '' && version_compare($c['latest'], Config::VERSION, '>'),
            'latest' => $c['latest'],
            'changes' => $c['changes'],
            'error' => $c['error'],
        ];
    }

    /** Pulls the new version and runs its installer. Returns the installed version. */
    public function apply()
    {
        $lock = fopen($this->dataDir . '/update.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new UserError('An update is already running.');
        }
        ignore_user_abort(true);
        $dir = $this->source();
        $this->fetch($dir);
        $version = $this->remoteVersion($dir);
        if (!version_compare($version, Config::VERSION, '>')) {
            throw new UserError('This is already the latest version.');
        }
        // Fast-forward only: never merges, and never overwrites files that were changed by hand.
        if ($this->git($dir, ['merge', '--ff-only', '--quiet', 'FETCH_HEAD'])[0] !== 0) {
            throw new UserError('The files in ' . $dir . ' were changed by hand, so the update was not installed. Undo those changes, then try again.');
        }
        list($code, $out) = $this->run(['timeout', '90', 'bash', $dir . '/install.sh'], $dir);
        if ($code !== 0) {
            error_log('dnsreport: install.sh failed: ' . $out);
            throw new UserError('The new version was downloaded, but its installer failed. Run this as root: bash ' . $dir . '/install.sh');
        }
        @unlink($this->dataDir . '/update.json');
        self::clearOpcache();
        return $version;
    }

    /** Makes PHP load the new files at once instead of its cached copies of the old ones. */
    private static function clearOpcache()
    {
        if (!function_exists('opcache_invalidate')) {
            return;
        }
        $module = dirname(__DIR__);
        $files = array_merge(
            glob($module . '/*.php') ?: [],
            glob($module . '/src/*.php') ?: [],
            [$module . '.php', dirname($module, 2) . '/addons/ajax/ajax_dnsreport.php']
        );
        foreach ($files as $f) {
            @opcache_invalidate($f, true);
        }
    }

    /** The git folder that install.sh was run from, after checking that it can be trusted. */
    private function source()
    {
        if (!function_exists('proc_open')) {
            throw new UserError('PHP cannot run commands on this server, so update from the shell.');
        }
        $dir = trim((string) @file_get_contents($this->dataDir . '/source'));
        if ($dir === '' || !is_dir($dir . '/.git')) {
            throw new UserError('Updates need a copy installed with git clone. See the README.');
        }
        foreach ([$dir, $dir . '/.git', $dir . '/.git/config', $dir . '/install.sh'] as $p) {
            if (@fileowner($p) !== 0 || (@fileperms($p) & 0022)) {
                throw new UserError('For safety, updates need ' . $dir . ' to be owned by root and not writable by other users.');
            }
        }
        $url = trim($this->git($dir, ['config', '--get', 'remote.origin.url'])[1]);
        $clean = preg_replace(['#^(https://)[^/@]*@#', '#(\.git)?/?$#'], ['$1', ''], $url, 1);
        if (strcasecmp($clean, $this->repo) !== 0) {
            throw new UserError('The folder ' . $dir . ' does not come from ' . $this->repo . '.');
        }
        return $dir;
    }

    private function fetch($dir)
    {
        if ($this->git($dir, ['fetch', '--quiet', '--no-tags', 'origin', self::BRANCH])[0] !== 0) {
            throw new UserError('Could not read the repository on GitHub. Check the connection. A private repository also needs saved git credentials for root.');
        }
    }

    private function remoteVersion($dir)
    {
        $src = $this->git($dir, ['show', 'FETCH_HEAD:module/dnsreport/src/Config.php'])[1];
        if (!preg_match("/const VERSION = '(\d+\.\d+\.\d+)';/", $src, $m)) {
            throw new UserError('The version on GitHub could not be read.');
        }
        return $m[1];
    }

    private function git($dir, array $args)
    {
        return $this->run(array_merge(['timeout', '25', 'git', '-c', 'core.hooksPath=/dev/null', '-C', $dir], $args), $dir);
    }

    /** @return array [exit code, output] */
    private function run(array $cmd, $cwd)
    {
        $env = [
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'HOME' => '/root',
            'LC_ALL' => 'C',
            'GIT_TERMINAL_PROMPT' => '0',
        ] + getenv();
        $line = implode(' ', array_map('escapeshellarg', $cmd));
        $p = proc_open($line, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes, $cwd, $env);
        if (!is_resource($p)) {
            return [127, ''];
        }
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [proc_close($p), $out];
    }

    /** The changelog entries that are newer than the installed version, as plain text. */
    public static function changes($changelog, $installed)
    {
        $out = [];
        foreach (preg_split('/^## /m', $changelog) as $i => $part) {
            $v = trim(strtok($part, "\n"));
            if ($i > 0 && preg_match('/^\d+\.\d+\.\d+$/', $v) && version_compare($v, $installed, '>')) {
                $out[] = trim(str_replace('`', '', substr($part, strlen(strtok($part, "\n")))));
            }
        }
        return preg_match('/^.{0,1500}/su', implode("\n", $out), $m) ? $m[0] : '';
    }
}
