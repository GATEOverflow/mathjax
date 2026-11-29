<?php
// Usage: php ocr-verify-cli.php [site-dir] [limit]   — processes queued OCR validations (run from cron)
if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit;
}
$site = !empty($argv[1]) && is_file(rtrim($argv[1], '/') . '/qa-config.php') ? rtrim($argv[1], '/') . '/' : '/var/www/html/qa/';
define('QA_BASE_DIR', $site);
require_once QA_BASE_DIR . 'qa-include/qa-base.php';
require_once __DIR__ . '/qa-ocr-verify.php';

$lock = fopen(sys_get_temp_dir() . '/ocr-verify-' . md5(QA_MYSQL_TABLE_PREFIX) . '.lock', 'c');
if (!flock($lock, LOCK_EX | LOCK_NB))
	exit(0);

qa_ocr_verify::ensureTable();
if (!qa_db_read_one_value(qa_db_query_sub("SELECT COUNT(*) FROM ^ocr_review WHERE status IN ('pending', 'processing')")))
	exit(0);
echo '[' . date('Y-m-d H:i:s') . '] ' . QA_MYSQL_TABLE_PREFIX . ' ' . qa_ocr_verify::runQueue(isset($argv[2]) ? max(1, (int)$argv[2]) : 20) . "\n";
