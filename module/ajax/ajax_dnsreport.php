<?php
/* DNS Report for CWP: AJAX endpoint, loaded by the CWP admin panel. */
require_once dirname(__DIR__, 2) . '/modules/dnsreport/bootstrap.php';

@set_time_limit(120);
$dnsreportResult = (new \CwpDnsReport\Handler(new \CwpDnsReport\Config()))->run($_SERVER['REQUEST_METHOD'], $_POST);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode($dnsreportResult, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
exit;
