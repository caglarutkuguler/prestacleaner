<?php
/**
 * @author    MEG Venture <info@megventure.com>
 * @copyright 2019-2026 MEG Venture & Consulting Ltd.
 * @license   https://opensource.org/licenses/MIT MIT License
 *
 * Guards the 3.7.0 monthly health e-mail. Runs without PrestaShop: `php tests/MonthlyReportTest.php`.
 * What it is here to catch: the report must be off by default, must go out at most once a month,
 * must go to one valid address only, must never clean anything, and a failed e-mail must not count
 * as the month's report.
 */
if (!defined('_PS_VERSION_')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
    define('_PS_VERSION_', 'test');
}

require_once dirname(__FILE__) . '/../classes/PrestaCleanerMonthlyReport.php';

$pass = 0;
$fail = 0;
function check($label, $ok)
{
    global $pass, $fail;
    if ($ok) {
        ++$pass;
    } else {
        ++$fail;
        echo 'FAIL ' . $label . PHP_EOL;
    }
}
$R = 'PrestaCleanerMonthlyReport';
$dec26 = mktime(12, 0, 0, 12, 26, 2026);
$jan1 = mktime(0, 0, 1, 1, 1, 2027);
$dec31 = mktime(23, 59, 59, 12, 31, 2026);

// --- due
check('off: never due', !$R::isDue(0, '', $dec26) && !$R::isDue(false, '2026-11', $dec26) && !$R::isDue('', '', $dec26) && !$R::isDue('0', '', $dec26));
check('on, never sent: due', $R::isDue(1, '', $dec26) && $R::isDue('1', false, $dec26));
check('on, sent last month: due', $R::isDue(1, '2026-11', $dec26));
check('on, sent this month: not due', !$R::isDue(1, '2026-12', $dec26) && !$R::isDue(1, '2026-12', $dec31));
check('new month: due again', $R::isDue(1, '2026-12', $jan1));
check('same month of another year: due', $R::isDue(1, '2025-12', $dec26));

// --- recipient
check('configured address wins', $R::recipient('me@example.com', 'shop@example.com') === 'me@example.com');
check('empty falls back to the shop', $R::recipient('', 'shop@example.com') === 'shop@example.com' && $R::recipient(false, 'shop@example.com') === 'shop@example.com');
check('bad configured falls back to the shop', $R::recipient('not an address', 'shop@example.com') === 'shop@example.com');
check('nothing valid: empty', $R::recipient('', '') === '' && $R::recipient('x', 'y') === '' && $R::recipient(null, null) === '');
check('trimmed', $R::recipient('  me@example.com ', '') === 'me@example.com');
foreach (['a@example.com,b@example.com', 'a@example.com; b@example.com', "a@example.com\nBcc: b@example.com", 'Name <a@example.com>', 'a@example.com b@example.com', '"a"@example.com', str_repeat('a', 250) . '@example.com', '', 'a@', '@example.com'] as $bad) {
    check('not one address: ' . json_encode($bad), !$R::isEmail($bad));
}
check('array is no address', !$R::isEmail(['a@example.com']));
check('plain address', $R::isEmail('owner+shop@sub.example.co.uk'));

// --- change
check('first report', $R::change(80, false) === null && $R::change(80, '') === null && $R::change(80, null) === null && $R::change(80, 'abc') === null);
check('no score', $R::change(null, 70) === null);
check('up', $R::change(91, '82') === 9);
check('down', $R::change(60, 82) === -22);
check('same', $R::change(82, '82') === 0);
check('previous zero counts', $R::change(10, '0') === 10 && $R::change(10, 0) === 10);

// --- findings
$f = $R::findings(['reasons' => [
    ['level' => 'warning', 'text' => '12 orphan database row(s) found - run "Check & fix".'],
    ['level' => 'info', 'text' => '<script>alert(1)</script>'],
    ['level' => 'info', 'text' => '  '],
    ['level' => 'info'],
]]);
check('html list', strpos($f['html'], '<ul><li>12 orphan database row(s) found - run &quot;Check &amp; fix&quot;.</li>') === 0 && substr($f['html'], -5) === '</ul>');
check('html escaped', strpos($f['html'], '<script>') === false && strpos($f['html'], '&lt;script&gt;') !== false);
check('two items', substr_count($f['html'], '<li>') === 2);
check('text list', $f['txt'] === "- 12 orphan database row(s) found - run \"Check & fix\".\n- <script>alert(1)</script>");
$none = $R::findings([]);
check('no findings', $none['html'] === '' && $none['txt'] === '');
check('findings not an array', $R::findings(['reasons' => 'x']) === ['html' => '', 'txt' => '']);

// --- usable
check('usable', $R::isUsable(['score' => 0, 'label' => 'Poor', 'reasons' => []]) && $R::isUsable(['score' => 100]));
check('failed report is not mailed', !$R::isUsable(['score' => null, 'error' => true]) && !$R::isUsable(['score' => 80, 'error' => true]) && !$R::isUsable(null) && !$R::isUsable([]) && !$R::isUsable(['score' => 'n/a']));

// --- source: the rules that only the shop can run
$root = dirname(__FILE__) . '/..';
$module = str_replace("\r\n", "\n", file_get_contents($root . '/prestacleaner.php'));
$cron = file_get_contents($root . '/controllers/front/cron.php');
$upgrade = file_get_contents($root . '/upgrade/upgrade-3.7.0.php');
$start = strpos($module, 'public function sendHealthReport(');
$send = substr($module, $start, strpos($module, "\n    }\n", $start) - $start);
check('send method found', $start !== false && strlen($send) > 500);
foreach (['runCheckAndFix', 'runCleanAndOptimize', 'runCartOrphanCleanup', 'runScheduledCleanup', 'runTruncate', 'runDeleteOrders', 'DELETE ', 'TRUNCATE'] as $forbidden) {
    check('report never calls ' . trim($forbidden), strpos($send, $forbidden) === false);
}
check('month is marked before the e-mail leaves', strpos($send, 'CONF_REPORT_LAST_MONTH, date(') < strpos($send, 'Mail::Send('));
check('mark is taken back when the e-mail fails', strpos($send, 'CONF_REPORT_LAST_MONTH, $previousMonth') > strpos($send, 'Mail::Send('));
check('test report leaves the month alone', substr_count($send, 'if (!$test) {') === 2);
check('score remembered only after a sent report', preg_match('/if \(\$sent\) \{\s+Configuration::updateGlobalValue\(self::CONF_REPORT_LAST_SCORE/', $send) === 1);
check('failed health check is not mailed', strpos($send, 'PrestaCleanerMonthlyReport::isUsable($report)') !== false);
check('off on install', strpos($module, 'updateGlobalValue(self::CONF_REPORT_ENABLED, 0)') !== false);
check('off after upgrade', strpos($upgrade, 'PrestaCleaner::CONF_REPORT_ENABLED => 0') !== false);
check('uninstall removes the four keys', strpos($module, 'self::CONF_REPORT_ENABLED, self::CONF_REPORT_EMAIL, self::CONF_REPORT_LAST_MONTH, self::CONF_REPORT_LAST_SCORE,') !== false);
check('cron sends after the cleanup and reports it', strpos($cron, 'PrestaCleaner::maybeSendMonthlyReport()') > strpos($cron, 'PrestaCleaner::runScheduledCleanup()') && strpos($cron, "'health_report_sent'") !== false);
check('back office: report without scheduled cleaning', strpos($module, 'if (!$cleanupDue && !$reportDue) {') !== false && strpos($module, 'if ($cleanupDue) {') !== false);
check('maybeSend never throws', preg_match('/public static function maybeSendMonthlyReport\(\)\s+\{\s+try \{/', $module) === 1);
check('address checked on save', strpos($module, '!PrestaCleanerMonthlyReport::isEmail($reportEmail)') !== false);
foreach (['en', 'tr'] as $iso) {
    foreach (['html', 'txt'] as $ext) {
        $tpl = (string) @file_get_contents($root . '/mails/' . $iso . '/prestacleaner_report.' . $ext);
        check("mail $iso.$ext has its variables", strpos($tpl, '{score}') !== false && strpos($tpl, '{label}') !== false && strpos($tpl, '{change}') !== false && strpos($tpl, '{reasons_' . $ext . '}') !== false && strpos($tpl, '{shop_name}') !== false);
    }
}
check('backup folder is not tied to the back-office constant', substr_count($module, '_PS_ADMIN_DIR_') === 2 && strpos($module, "if (defined('_PS_ADMIN_DIR_')) {") !== false);
check('no backup outside the backups folder', strpos($module, "\$handle = \$dir !== '' ? @gzopen(\$dir.\$filename, 'wb9') : false;") !== false);
check('version 3.7.0', strpos($module, "\$this->version = '3.7.0';") !== false && strpos(file_get_contents($root . '/config.xml'), '3.7.0') !== false);

echo $pass . ' passed, ' . $fail . ' failed' . PHP_EOL;
exit($fail ? 1 : 0);
