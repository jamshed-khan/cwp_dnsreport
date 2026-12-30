<?php
/* DNS Report for CWP: module page (index.php?module=dnsreport). */
if (!isset($include_path)) {
    echo 'invalid access';
    exit();
}
require_once __DIR__ . '/dnsreport/bootstrap.php';

$dnsreportLangFile = __DIR__ . '/language/en/dnsreport.ini';
if (isset($_GET['lang']) && is_string($_GET['lang']) && preg_match('/^[a-z]{2}(-[a-zA-Z]{2})?$/D', $_GET['lang'])
    && is_file(__DIR__ . '/language/' . $_GET['lang'] . '/dnsreport.ini')) {
    $dnsreportLangFile = __DIR__ . '/language/' . $_GET['lang'] . '/dnsreport.ini';
}
$dnsreportLang = parse_ini_file($dnsreportLangFile) ?: [];

try {
    $dnsreportConfig = new \CwpDnsReport\Config();
} catch (\Exception $e) {
    echo '<div class="alert alert-danger">' . htmlspecialchars($e->getMessage()) . '</div>';
    return;
}

// Fallback for panels where loader_ajax.php does not answer: the same handler,
// with the JSON wrapped in a marker because CWP prints its page around the module.
if (isset($_POST['dnsreport_inline'])) {
    @set_time_limit(120);
    $dnsreportResult = (new \CwpDnsReport\Handler($dnsreportConfig))->run($_SERVER['REQUEST_METHOD'], $_POST);
    echo '<!--DNSREPORT:' . base64_encode(json_encode($dnsreportResult, JSON_INVALID_UTF8_SUBSTITUTE)) . ':DNSREPORT-->';
    return;
}

$dnsreportBoot = [
    'csrf' => $dnsreportConfig->csrf(),
    'settings' => $dnsreportConfig->publicView(),
    'version' => \CwpDnsReport\Config::VERSION,
];
$t = function ($key) use ($dnsreportLang) {
    return htmlspecialchars($dnsreportLang[$key] ?? $key, ENT_QUOTES);
};
?>
<style><?php readfile(__DIR__ . '/dnsreport/assets/dnsreport.css'); ?></style>
<?php require __DIR__ . '/dnsreport/view.php'; ?>
<script>window.DNSREPORT = <?php echo json_encode($dnsreportBoot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;</script>
<script><?php readfile(__DIR__ . '/dnsreport/assets/dnsreport.js'); ?></script>
