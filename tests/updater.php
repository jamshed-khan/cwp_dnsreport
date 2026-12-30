<?php
// Run as root: php tests/updater.php
require __DIR__ . '/../module/dnsreport/bootstrap.php';
use CwpDnsReport\Config;
use CwpDnsReport\Handler;
use CwpDnsReport\Updater;

$fails = 0;
$count = 0;
function check($label, $got, $want = true)
{
    global $fails, $count;
    $count++;
    if ($got !== $want) {
        $fails++;
        echo "FAIL $label\n  got  " . json_encode($got) . "\n  want " . json_encode($want) . "\n";
    }
}
$dir = sys_get_temp_dir() . '/dnsreport-updater-' . getmypid();
mkdir($dir);
register_shutdown_function(function () use ($dir) {
    shell_exec('rm -rf ' . escapeshellarg($dir));
});
$cfg = new Config("$dir/data");

// updater, against a local repository
$sh = function ($c) use ($dir) {
    exec("cd $dir && export HOME=$dir GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@t GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@t; umask 022; ($c) 2>&1", $o, $rc);
    return $rc === 0 ? true : implode("\n", $o);
};
$release = function ($v, $install) use ($dir, $sh) {
    file_put_contents("$dir/up/module/dnsreport/src/Config.php", "<?php\n    const VERSION = '$v';\n");
    file_put_contents("$dir/up/CHANGELOG.md", "# Changelog\n\n## $v\n\n- Shiny\n\n## 0.0.1\n\n- Old\n");
    file_put_contents("$dir/up/install.sh", $install);
    return $sh("cd up && git add -A && git commit -qm $v");
};
check('repo made', $sh('mkdir -p up/module/dnsreport/src && git init -q -b main up'));
$release(Config::VERSION, "exit 0\n");
check('cloned', $sh('git clone -q up clone'));
$u = new Updater("$dir/data", "$dir/up");
check('not a git copy', strpos($u->check(true)['error'], 'git clone') !== false);
file_put_contents("$dir/data/source", "$dir/clone\n");
check('no update', [$u->check(true)['available'], $u->check(true)['error']], [false, '']);
$release('99.0.0', "touch $dir/installed\n");
check('check is cached', $u->check(false)['available'], false);
$old = json_decode(file_get_contents("$dir/data/update.json"), true);
$old['checked'] -= 3601;
file_put_contents("$dir/data/update.json", json_encode($old));
check('checked again after an hour', $u->check(false)['available']);
$c = $u->check(true);
check('update found', [$c['available'], $c['latest'], $c['changes']], [true, '99.0.0', '- Shiny']);
check('other repository refused', strpos((new Updater("$dir/data"))->check(true)['error'], 'does not come from') !== false);
chmod("$dir/clone/install.sh", 0666);
check('writable copy refused', strpos($u->check(true)['error'], 'owned by root') !== false);
chmod("$dir/clone/install.sh", 0644);
$h2 = new Handler($cfg, 53, $u);
check('update needs csrf', $h2->run('POST', ['do' => 'update_apply'])['ok'], false);
file_put_contents("$dir/clone/install.sh", "changed\n");
check('local changes kept', strpos($h2->run('POST', ['do' => 'update_apply', 'csrf' => $cfg->csrf()])['error'], 'by hand') !== false);
$sh('git -C clone checkout -q install.sh');
check('update installed', $h2->run('POST', ['do' => 'update_apply', 'csrf' => $cfg->csrf()]), ['ok' => true, 'version' => '99.0.0']);
check('installer ran', is_file("$dir/installed"));
$release('99.0.1', "exit 3\n");
check('failed installer reported', strpos($h2->run('POST', ['do' => 'update_apply', 'csrf' => $cfg->csrf()])['error'], 'installer failed') !== false);
$sh('mv up away');
check('unreachable repository', strpos($u->check(true)['error'], 'Could not read') !== false);

echo $fails ? "$fails of $count checks failed\n" : "All $count checks passed\n";
exit($fails ? 1 : 0);
