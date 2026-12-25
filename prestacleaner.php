<?php
/**
 * @author    MEG Venture <info@megventure.com>
 * @copyright 2019-2026 MEG Venture & Consulting Ltd.
 * @license   https://opensource.org/licenses/MIT MIT License
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/PrestaCleanerMonthlyReport.php';

/**
 * Safely cleans up a PrestaShop database and its related files: fixes orphan
 * rows left behind by deleted products/orders/modules, clears abandoned carts
 * and dead cart rules, and (optionally) wipes the whole catalog or the whole
 * order/customer history to reset a store to a fresh state.
 *
 * Every action can create a scoped backup of only the rows it is about to
 * touch before it runs, every destructive action requires typing a literal
 * confirmation phrase (not just a checkbox), and every action has a
 * "Preview" dry-run that reports what would happen without changing anything.
 */
class PrestaCleaner extends Module
{
    /** @var string Prefix used for every backup file this module writes, so cleanup/listing never touches anyone else's backups. */
    const BACKUP_PREFIX = 'prestacleaner_';

    const CONF_CRON_TOKEN = 'PRESTACLEANER_CRON_TOKEN';
    const CONF_AUTO_ENABLED = 'PRESTACLEANER_AUTO_ENABLED';
    const CONF_AUTO_INTERVAL_DAYS = 'PRESTACLEANER_AUTO_INTERVAL_DAYS';
    const CONF_AUTO_LAST_RUN = 'PRESTACLEANER_AUTO_LAST_RUN';
    const CONF_AUTO_LAST_RESULT = 'PRESTACLEANER_AUTO_LAST_RESULT';
    const CONF_BACKUP_BEFORE_FIX = 'PRESTACLEANER_BACKUP_BEFORE_FIX';
    const CONF_BACKUP_BEFORE_OPTIMIZE = 'PRESTACLEANER_BACKUP_BEFORE_OPTIMIZE';
    const CONF_BACKUP_BEFORE_TRUNCATE = 'PRESTACLEANER_BACKUP_BEFORE_TRUNCATE';
    const CONF_BACKUP_BEFORE_DELETE_ORDERS = 'PRESTACLEANER_BACKUP_BEFORE_DELETE_ORDERS';
    const CONF_BACKUP_BEFORE_CART_ORPHANS = 'PRESTACLEANER_BACKUP_BEFORE_CART_ORPHANS';
    const CONF_AUTO_CART_ORPHANS = 'PRESTACLEANER_AUTO_CART_ORPHANS';
    const CONF_BACKUP_RETENTION_DAYS = 'PRESTACLEANER_BACKUP_RETENTION_DAYS';
    const CONF_HEALTH_CACHE = 'PRESTACLEANER_HEALTH_CACHE';
    const CONF_REPORT_ENABLED = 'PRESTACLEANER_REPORT_ENABLED';
    const CONF_REPORT_EMAIL = 'PRESTACLEANER_REPORT_EMAIL';
    const CONF_REPORT_LAST_MONTH = 'PRESTACLEANER_REPORT_LAST_MONTH';
    const CONF_REPORT_LAST_SCORE = 'PRESTACLEANER_REPORT_LAST_SCORE';

    /** Auto (scheduled) runs only ever perform these backed-up orphan cleanups ('cart_orphans' only when opted in). Truncation can never be scheduled. */
    const AUTO_RUN_ACTIONS = ['fix', 'optimize', 'cart_orphans'];

    /** Preview tables list at most this many rows per pattern; the counts above them are always the full totals. */
    const CART_ORPHANS_PREVIEW_LIMIT = 200;

    /** Typed, case-insensitive confirmation phrases required (server-side) before either truncation runs. */
    const CONFIRM_PHRASE_CATALOG = 'DELETE CATALOG';
    const CONFIRM_PHRASE_SALES = 'DELETE ORDERS';

    /** @var array Dry-run results gathered during this request, keyed by action, rendered inline under the matching panel. */
    protected $previewResults = [];

    public function __construct()
    {
        $this->name = 'prestacleaner';
        $this->tab = 'administration';
        $this->version = '3.7.0';
        $this->author = 'MEG Venture';
        $this->need_instance = 0;
        $this->multishop_context = Shop::CONTEXT_ALL;
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->trans('Database Cleaner - Safe Cleanup, Backup & Scheduler', [], 'Modules.Prestacleaner.Admin');
        $this->description = $this->trans('Safely remove orphan database rows, reset your catalog or orders, and keep your store lean - with automatic backups, a dry-run preview, scheduled maintenance and a one-glance health score.', [], 'Modules.Prestacleaner.Admin');
        $this->confirmUninstall = $this->trans('Are you sure you want to uninstall? Your saved settings will be removed; any backup files already on disk are kept untouched.', [], 'Modules.Prestacleaner.Admin');
        $this->ps_versions_compliancy = ['min' => '1.7.0.0', 'max' => _PS_VERSION_];
    }

    public function install()
    {
        require_once _PS_MODULE_DIR_ . 'prestacleaner/classes/MegVentureReviewNudge.php';

        return parent::install()
            && $this->registerHook('actionAdminControllerSetMedia')
            && $this->registerHook('dashboardZoneOne')
            && PrestaCleanerReviewNudge::onInstall()
            && Configuration::updateGlobalValue(self::CONF_CRON_TOKEN, self::generateCronToken())
            && Configuration::updateGlobalValue(self::CONF_AUTO_ENABLED, 0)
            && Configuration::updateGlobalValue(self::CONF_AUTO_INTERVAL_DAYS, 30)
            && Configuration::updateGlobalValue(self::CONF_AUTO_LAST_RUN, 0)
            && Configuration::updateGlobalValue(self::CONF_BACKUP_BEFORE_FIX, 1)
            && Configuration::updateGlobalValue(self::CONF_BACKUP_BEFORE_OPTIMIZE, 1)
            && Configuration::updateGlobalValue(self::CONF_BACKUP_BEFORE_TRUNCATE, 1)
            && Configuration::updateGlobalValue(self::CONF_BACKUP_BEFORE_DELETE_ORDERS, 1)
            && Configuration::updateGlobalValue(self::CONF_BACKUP_BEFORE_CART_ORPHANS, 1)
            && Configuration::updateGlobalValue(self::CONF_AUTO_CART_ORPHANS, 0)
            && Configuration::updateGlobalValue(self::CONF_BACKUP_RETENTION_DAYS, 14)
            && Configuration::updateGlobalValue(self::CONF_REPORT_ENABLED, 0)
            && Configuration::updateGlobalValue(self::CONF_REPORT_EMAIL, '');
    }

    public function uninstall()
    {
        require_once _PS_MODULE_DIR_ . 'prestacleaner/classes/MegVentureReviewNudge.php';
        PrestaCleanerReviewNudge::onUninstall();

        foreach ([
            self::CONF_CRON_TOKEN, self::CONF_AUTO_ENABLED, self::CONF_AUTO_INTERVAL_DAYS,
            self::CONF_AUTO_LAST_RUN, self::CONF_AUTO_LAST_RESULT, self::CONF_BACKUP_BEFORE_FIX,
            self::CONF_BACKUP_BEFORE_OPTIMIZE, self::CONF_BACKUP_BEFORE_TRUNCATE,
            self::CONF_BACKUP_BEFORE_DELETE_ORDERS, self::CONF_BACKUP_BEFORE_CART_ORPHANS, self::CONF_AUTO_CART_ORPHANS,
            self::CONF_BACKUP_RETENTION_DAYS, self::CONF_HEALTH_CACHE,
            self::CONF_REPORT_ENABLED, self::CONF_REPORT_EMAIL, self::CONF_REPORT_LAST_MONTH, self::CONF_REPORT_LAST_SCORE,
        ] as $key) {
            Configuration::deleteByName($key);
        }

        return parent::uninstall();
    }

    /**
     * Best-effort scheduler for shops without real server-cron access: once
     * per admin page load we check whether a run is due, and if so run it
     * AFTER the response has already been sent to the browser so the
     * merchant never feels the extra query time.
     */
    public function hookActionAdminControllerSetMedia()
    {
        $cleanupDue = false;
        if (Configuration::get(self::CONF_AUTO_ENABLED)) {
            $intervalDays = max(1, (int) Configuration::get(self::CONF_AUTO_INTERVAL_DAYS));
            $lastRun = (int) Configuration::get(self::CONF_AUTO_LAST_RUN);
            $cleanupDue = (time() - $lastRun) >= ($intervalDays * 86400);
        }
        // The monthly health e-mail has its own switch: it is sent even when scheduled cleaning is off.
        $reportDue = PrestaCleanerMonthlyReport::isDue(
            Configuration::get(self::CONF_REPORT_ENABLED),
            Configuration::get(self::CONF_REPORT_LAST_MONTH),
            time()
        );
        if (!$cleanupDue && !$reportDue) {
            return;
        }

        register_shutdown_function(function () use ($cleanupDue, $reportDue) {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            if ($cleanupDue) {
                self::runScheduledCleanup();
            }
            if ($reportDue) {
                self::maybeSendMonthlyReport();
            }
        });
    }

    /**
     * Sends the monthly health e-mail when it is switched on and none went out this month.
     * Called by the cron address and by the back-office fallback; never throws.
     *
     * @return bool whether a report was sent
     */
    public static function maybeSendMonthlyReport()
    {
        try {
            if (!PrestaCleanerMonthlyReport::isDue(
                Configuration::get(self::CONF_REPORT_ENABLED),
                Configuration::get(self::CONF_REPORT_LAST_MONTH),
                time()
            )) {
                return false;
            }
            $module = Module::getInstanceByName('prestacleaner');

            return $module instanceof self ? $module->sendHealthReport(false) : false;
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('PrestaCleaner monthly report: '.$e->getMessage(), 3);

            return false;
        }
    }

    /**
     * Address the health report goes to; '' when neither the setting nor the shop has one.
     */
    public function getReportRecipient()
    {
        return PrestaCleanerMonthlyReport::recipient(
            Configuration::get(self::CONF_REPORT_EMAIL),
            Configuration::get('PS_SHOP_EMAIL')
        );
    }

    /**
     * Computes the health score and mails it. Reads only; nothing is cleaned by it.
     *
     * A regular report marks the month before the e-mail leaves, so two triggers at the same
     * moment cannot send two; the mark is taken back when the e-mail cannot be sent. A test
     * report leaves the month and the remembered score alone.
     *
     * @param bool $test
     *
     * @return bool
     */
    public function sendHealthReport($test = false)
    {
        $to = $this->getReportRecipient();
        if ($to === '') {
            return false;
        }
        $report = self::computeHealthReportCached(0);
        if (!PrestaCleanerMonthlyReport::isUsable($report)) {
            return false;
        }
        $previousMonth = (string) Configuration::get(self::CONF_REPORT_LAST_MONTH);
        $previousScore = Configuration::get(self::CONF_REPORT_LAST_SCORE);
        if (!$test) {
            Configuration::updateGlobalValue(self::CONF_REPORT_LAST_MONTH, date('Y-m'));
        }

        $change = PrestaCleanerMonthlyReport::change($report['score'], $previousScore);
        if ($change === null) {
            $changeText = $this->trans('This is the first report.', [], 'Modules.Prestacleaner.Admin');
        } elseif ($change === 0) {
            $changeText = $this->trans('No change since the last report.', [], 'Modules.Prestacleaner.Admin');
        } else {
            $changeText = sprintf(
                $this->trans('%1$s points since the last report (%2$d).', [], 'Modules.Prestacleaner.Admin'),
                ($change > 0 ? '+' : '').$change,
                (int) $previousScore
            );
        }
        $findings = PrestaCleanerMonthlyReport::findings($report);
        $idLang = (int) Configuration::get('PS_LANG_DEFAULT');
        $sent = false;
        try {
            $sent = (bool) Mail::Send(
                $idLang,
                'prestacleaner_report',
                sprintf(
                    $this->trans('Store health report: %1$d/100 - %2$s', [], 'Modules.Prestacleaner.Admin'),
                    (int) $report['score'],
                    (string) $report['label']
                ),
                [
                    '{shop_name}' => (string) Configuration::get('PS_SHOP_NAME'),
                    '{score}' => (int) $report['score'],
                    '{label}' => Tools::safeOutput((string) $report['label']),
                    '{change}' => Tools::safeOutput($changeText),
                    '{reasons_html}' => $findings['html'],
                    '{reasons_txt}' => $findings['txt'],
                ],
                $to,
                null,
                null,
                null,
                null,
                null,
                dirname(__FILE__).'/mails/',
                false
            );
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('PrestaCleaner health report e-mail: '.$e->getMessage(), 3);
        }

        if (!$test) {
            if ($sent) {
                Configuration::updateGlobalValue(self::CONF_REPORT_LAST_SCORE, (int) $report['score']);
            } else {
                Configuration::updateGlobalValue(self::CONF_REPORT_LAST_MONTH, $previousMonth);
            }
        }

        return $sent;
    }

    /**
     * A store-health card in the LEFT column of the PrestaShop Dashboard
     * only - `dashboardZoneOne` (no "display" prefix) is the hook
     * AdminDashboardController actually renders into its own left-hand
     * column; `displayDashboardTop` (used by an earlier version of this
     * widget) is rendered by the shared page-header toolbar included on
     * EVERY back-office page, which is why it showed up outside the
     * Dashboard too. Self-contained inline <style>: a module's own CSS
     * never loads on the Dashboard controller, only on its own configure
     * page, so the circle badge is redrawn here rather than assumed shared.
     */
    public function hookDashboardZoneOne($params)
    {
        if (!$this->active) {
            return '';
        }

        try {
            $report = self::computeHealthReportCached(3600);
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('PrestaCleaner dashboard widget: '.$e->getMessage(), 2);

            return '';
        }

        // computeHealthReportCached() already logs and never throws for a failed
        // computation; a null score here means "nothing to show", not "score 0".
        if (!empty($report['error']) || !isset($report['score'])) {
            return '';
        }

        $score = (int) $report['score'];
        $label = isset($report['label']) ? (string) $report['label'] : '';
        $reasons = (isset($report['reasons']) && is_array($report['reasons'])) ? $report['reasons'] : [];

        $badgeClass = 'prestacleaner-dash-poor';
        if ($score >= 90) {
            $badgeClass = 'prestacleaner-dash-excellent';
        } elseif ($score >= 70) {
            $badgeClass = 'prestacleaner-dash-good';
        } elseif ($score >= 40) {
            $badgeClass = 'prestacleaner-dash-attention';
        }

        $reasonsHtml = '';
        foreach (array_slice($reasons, 0, 2) as $reason) {
            $reasonsHtml .= '<li>'.Tools::safeOutput(isset($reason['text']) ? $reason['text'] : '').'</li>';
        }

        return '<style>
                .prestacleaner-dash-badge{width:80px;height:80px;border-radius:50%;margin:0 auto;
                    display:flex;align-items:center;justify-content:center;color:#fff;font-size:26px;font-weight:700}
                .prestacleaner-dash-excellent{background:#4CAF50}
                .prestacleaner-dash-good{background:#8BC34A}
                .prestacleaner-dash-attention{background:#FF9800}
                .prestacleaner-dash-poor{background:#F44336}
                .prestacleaner-dash-reasons{list-style:none;margin:8px 0;padding:0;font-size:12px;text-align:left}
                .prestacleaner-dash-reasons li{padding:2px 0}
            </style>
            <div class="panel">
                <div class="panel-heading"><i class="icon-dashboard"></i> '.$this->trans('Store health', [], 'Modules.Prestacleaner.Admin').'</div>
                <div class="panel-body" style="text-align:center">
                    <div class="prestacleaner-dash-badge '.$badgeClass.'">'.$score.'</div>
                    <div style="margin-top:8px;font-weight:600">'.Tools::safeOutput($label).'</div>
                    <ul class="prestacleaner-dash-reasons">'.$reasonsHtml.'</ul>
                    <a href="'.$this->getConfigureUrl().'" class="btn btn-default btn-xs">'.$this->trans('Open', [], 'Modules.Prestacleaner.Admin').'</a>
                    <div style="margin-top:8px;font-size:11px;color:#999">'.sprintf($this->trans('Data from the %s module.', [], 'Modules.Prestacleaner.Admin'), Tools::safeOutput($this->displayName)).'</div>
                </div>
            </div>';
    }

    /**
     * Runs the safe (never-destructive) maintenance actions and records the
     * outcome, whether triggered by the BO-visit fallback or by the cron
     * front controller. Never runs a catalog/sales truncation.
     */
    public static function runScheduledCleanup()
    {
        $backupBeforeOptimize = (bool) Configuration::get(self::CONF_BACKUP_BEFORE_OPTIMIZE);
        $result = [
            'fix' => self::runCheckAndFix((bool) Configuration::get(self::CONF_BACKUP_BEFORE_FIX)),
            'optimize' => self::runCleanAndOptimize($backupBeforeOptimize),
            // Opt-in: unlike the two above it removes lines from carts a shopper
            // may still have open, so it only joins the schedule when ticked.
            'cart_orphans' => Configuration::get(self::CONF_AUTO_CART_ORPHANS)
                ? self::runCartOrphanCleanup((bool) Configuration::get(self::CONF_BACKUP_BEFORE_CART_ORPHANS), 'scheduled')
                : null,
            'ran_at' => date('Y-m-d H:i:s'),
        ];

        Configuration::updateGlobalValue(self::CONF_AUTO_LAST_RUN, time());
        Configuration::updateGlobalValue(self::CONF_AUTO_LAST_RESULT, json_encode([
            'fix_queries' => count($result['fix']),
            'optimize_queries' => count($result['optimize']),
            'cart_orphans_rows' => $result['cart_orphans'] ? array_sum(array_column($result['cart_orphans']['logs'], 'count')) : null,
            'ran_at' => $result['ran_at'],
        ]));

        // So the Dashboard widget reflects the improvement immediately instead of
        // waiting up to an hour for its own cache to expire.
        self::computeHealthReportCached(0);

        return $result;
    }

    public function getCronUrl()
    {
        return $this->context->link->getModuleLink($this->name, 'cron', ['token' => Configuration::get(self::CONF_CRON_TOKEN)], null);
    }

    /**
     * Cryptographically strong cron secret (32 hex chars / 128 bits).
     *
     * @return string
     */
    public static function generateCronToken()
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Legacy tokens came from Tools::passwdGen(32) (mt_rand-backed on PS 1.7 era
     * cores — CWE-330). Strong tokens are exactly 32 lowercase hex chars.
     *
     * @param string $token
     *
     * @return bool
     */
    public static function isWeakCronToken($token)
    {
        $token = (string) $token;

        return $token === '' || !preg_match('/^[a-f0-9]{32}$/', $token);
    }

    /**
     * Rotate empty/legacy cron secrets in place. Returns true when a new token
     * was written (caller should tell the merchant to update any server cron).
     *
     * @return bool
     */
    public static function ensureStrongCronToken()
    {
        $token = (string) Configuration::get(self::CONF_CRON_TOKEN);
        if (!self::isWeakCronToken($token)) {
            return false;
        }

        Configuration::updateGlobalValue(self::CONF_CRON_TOKEN, self::generateCronToken());

        return true;
    }

    /*
     * ----------------------------------------------------------------
     * Backup engine
     *
     * These are lightweight, targeted SQL snapshots meant as a temporary
     * undo net for the module's own actions - NOT a replacement for a real
     * hosting/disaster-recovery backup (files, uploads and images are never
     * included). Dumps are written to the SAME folder PrestaShop's own
     * Advanced Parameters > DB Backup page reads from, so an admin who
     * needs to restore one uses that trusted, already-audited core screen
     * instead of a second restore engine this module would have to
     * maintain itself.
     * ----------------------------------------------------------------
     */

    protected static function t($table)
    {
        return _DB_PREFIX_.$table;
    }

    /**
     * The back-office folder. Its constant exists only inside the back office; the cron address
     * runs in the front office, where the folder is found by what every back-office folder holds.
     *
     * @return string '' when it cannot be found
     */
    public static function getAdminDir()
    {
        static $found = null;

        if (defined('_PS_ADMIN_DIR_')) {
            return rtrim(_PS_ADMIN_DIR_, '/\\');
        }
        if ($found === null) {
            $found = '';
            foreach (glob(rtrim(_PS_ROOT_DIR_, '/\\').'/*', GLOB_ONLYDIR) ?: [] as $dir) {
                if (is_file($dir.'/index.php') && is_dir($dir.'/themes')
                    && (is_dir($dir.'/backups') || is_file($dir.'/get-file-admin.php') || is_dir($dir.'/filemanager'))
                ) {
                    $found = $dir;
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * @return string folder with a trailing separator; '' when the back-office folder is unknown
     */
    public static function getBackupDir()
    {
        $adminDir = self::getAdminDir();
        if ($adminDir === '') {
            return '';
        }
        $dir = $adminDir.DIRECTORY_SEPARATOR.'backups'.DIRECTORY_SEPARATOR;

        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if (is_dir($dir) && !file_exists($dir.'.htaccess')) {
            @file_put_contents($dir.'.htaccess', "<Files ~ \"\.(sql|gz)$\">\nOrder Allow,Deny\nDeny from all\n</Files>\n");
        }
        if (is_dir($dir) && !file_exists($dir.'index.php')) {
            @file_put_contents($dir.'index.php', "<?php\nheader('Location: ../');\nexit;\n");
        }

        return $dir;
    }

    /**
     * @return array<int,array{file:string,label:string,size:int,date:int}>
     */
    public static function listBackups()
    {
        $dir = self::getBackupDir();
        $out = [];
        if ($dir === '') {
            return $out;
        }

        foreach (glob($dir.self::BACKUP_PREFIX.'*.sql.gz') ?: [] as $path) {
            $file = basename($path);
            $label = preg_replace('/^'.preg_quote(self::BACKUP_PREFIX, '/').'/', '', $file);
            $label = preg_replace('/\.sql\.gz$/', '', $label);
            $out[] = [
                'file' => $file,
                'label' => $label,
                'size' => (int) @filesize($path),
                'date' => (int) @filemtime($path),
            ];
        }

        usort($out, function ($a, $b) {
            return $b['date'] <=> $a['date'];
        });

        return $out;
    }

    protected static function isOwnBackupFilename($filename)
    {
        $filename = basename($filename);

        return $filename !== '' && strpos($filename, self::BACKUP_PREFIX) === 0 && substr($filename, -7) === '.sql.gz';
    }

    public static function deleteBackup($filename)
    {
        if (!self::isOwnBackupFilename($filename)) {
            return false;
        }

        $dir = self::getBackupDir();
        if ($dir === '') {
            return false;
        }
        $path = $dir.basename($filename);

        return file_exists($path) && @unlink($path);
    }

    public static function purgeOldBackups($retentionDays)
    {
        $retentionDays = max(0, (int) $retentionDays);
        if ($retentionDays === 0) {
            return 0;
        }

        $cutoff = time() - ($retentionDays * 86400);
        $deleted = 0;
        foreach (self::listBackups() as $backup) {
            if ($backup['date'] < $cutoff && self::deleteBackup($backup['file'])) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Opens a new gzipped SQL dump file and returns its handle plus path;
     * callers stream rows into it with writeTableRowsToBackup() and must
     * close it with gzclose().
     */
    protected static function openBackup($label)
    {
        $filename = self::BACKUP_PREFIX.date('Ymd-His').'-'.preg_replace('/[^a-z0-9\-]+/i', '', $label).'.sql.gz';
        $dir = self::getBackupDir();
        // Never write a dump anywhere but the back-office backups folder.
        $handle = $dir !== '' ? @gzopen($dir.$filename, 'wb9') : false;

        if (!$handle) {
            return [false, null];
        }

        gzwrite($handle, "-- PrestaCleaner backup\n-- Label: ".$label."\n-- Created: ".date('Y-m-d H:i:s')."\n\n");

        return [$filename, $handle];
    }

    /**
     * Dumps every row of a table matching an optional WHERE fragment into an
     * already-open backup handle, paginated so large tables never have to
     * fit in memory at once.
     */
    protected static function writeTableRowsToBackup($handle, $table, $whereSql = '1')
    {
        $physicalTable = self::t($table);
        $offset = 0;
        $pageSize = 500;
        $rowsWritten = 0;

        do {
            $rows = Db::getInstance()->executeS(
                'SELECT * FROM `'.bqSQL($physicalTable).'` WHERE '.$whereSql.' LIMIT '.$pageSize.' OFFSET '.(int) $offset
            );
            if (!is_array($rows) || !count($rows)) {
                break;
            }

            $columns = array_keys($rows[0]);
            $values = [];
            foreach ($rows as $row) {
                $escaped = array_map(function ($value) {
                    return $value === null ? 'NULL' : "'".pSQL($value, true)."'";
                }, $row);
                $values[] = '('.implode(',', $escaped).')';
            }

            gzwrite(
                $handle,
                'INSERT INTO `'.bqSQL($physicalTable).'` (`'.implode('`,`', $columns).'`) VALUES '.implode(',', $values).";\n"
            );

            $rowsWritten += count($rows);
            $offset += $pageSize;
        } while (count($rows) === $pageSize);

        return $rowsWritten;
    }

    /**
     * Full-table snapshot (structure + every row) used before a
     * catalog/sales truncation, where the whole table is about to be wiped.
     */
    public static function backupFullTables(array $tables, $label)
    {
        [$filename, $handle] = self::openBackup($label);
        if (!$handle) {
            return false;
        }

        foreach ($tables as $table) {
            $physicalTable = self::t($table);
            $create = Db::getInstance()->executeS('SHOW CREATE TABLE `'.bqSQL($physicalTable).'`');
            if (!$create) {
                continue;
            }
            $createSql = current($create[0]);
            gzwrite($handle, 'DROP TABLE IF EXISTS `'.bqSQL($physicalTable)."`;\n".$createSql.";\n");
            self::writeTableRowsToBackup($handle, $table);
        }

        gzclose($handle);

        return $filename;
    }

    /*
     * ----------------------------------------------------------------
     * Referential-integrity cleanup ("Check & fix")
     *
     * Every step below runs in BOTH 'apply' and 'preview' mode through the
     * same code path (applyOrCount), so the dry-run report can never drift
     * out of sync with what actually happens when the admin clicks Apply.
     * ----------------------------------------------------------------
     */

    public static function runCheckAndFix($backup = true)
    {
        $handle = null;
        $backupFile = false;
        if ($backup) {
            [$backupFile, $handle] = self::openBackup('check-and-fix');
        }

        $logs = self::processCheckAndFix('apply', $handle);

        if ($handle) {
            gzclose($handle);
        }

        Category::regenerateEntireNtree();
        Image::clearTmpDir();
        self::clearAllCaches();

        return ['logs' => $logs, 'backup_file' => $backupFile];
    }

    public static function previewCheckAndFix()
    {
        return self::processCheckAndFix('preview', null);
    }

    /**
     * One query for the whole run instead of one per table: the set of
     * `_DB_PREFIX_`-prefixed tables that actually exist right now, keyed by
     * physical (prefixed) name for an O(1) isset() check.
     */
    protected static function getExistingTables()
    {
        static $tables = null;

        if ($tables === null) {
            $tables = [];
            $rows = Db::getInstance()->executeS(
                'SHOW TABLES LIKE "'.preg_replace('/([%_])/', '\\$1', _DB_PREFIX_).'%"'
            );
            foreach ($rows as $row) {
                $tables[current($row)] = true;
            }
        }

        return $tables;
    }

    protected static function processCheckAndFix($mode, $handle)
    {
        $db = Db::getInstance();
        $logs = [];

        // Duplicate configuration rows (same group/shop/name stored more than once).
        $seen = [];
        $duplicateIds = [];
        foreach ($db->executeS('SELECT id_configuration, id_shop_group, id_shop, name FROM '.self::t('configuration')) as $row) {
            $key = $row['id_shop_group'].'-|-'.$row['id_shop'].'-|-'.$row['name'];
            if (isset($seen[$key])) {
                $duplicateIds[] = (int) $row['id_configuration'];
            } else {
                $seen[$key] = true;
            }
        }
        if ($duplicateIds) {
            self::applyOrCount(
                $mode, $logs, $handle, 'configuration', 'id_configuration IN ('.implode(',', $duplicateIds).')',
                'duplicate configuration setting(s)'
            );
        }

        // configuration_lang rows with no parent (or whose parent has an empty name).
        self::applyOrCount(
            $mode, $logs, $handle, 'configuration_lang',
            '`id_configuration` NOT IN (SELECT `id_configuration` FROM `'.bqSQL(self::t('configuration')).'`)
                OR `id_configuration` IN (SELECT `id_configuration` FROM `'.bqSQL(self::t('configuration')).'` WHERE name IS NULL OR name = "")',
            'orphan configuration translation(s)'
        );

        // ~110 known parent/child relationships across core (and a few module) tables.
        // A handful of these table names date back to PrestaShop 1.6/1.7 and no
        // longer exist on newer core (e.g. `referrer`/`referrer_cache`, dropped
        // between 1.7.2 and 8.2) - checked against the real schema rather than
        // assumed, so a table core has since removed is skipped, not fatal.
        $existingTables = self::getExistingTables();
        foreach (self::sortByDependency(self::getCheckAndFixQueries()) as $rule) {
            [$table, $column, $refTable, $refColumn] = $rule;
            if (isset($rule[4]) && !Module::isInstalled($rule[4])) {
                continue;
            }
            if (!isset($existingTables[self::t($table)]) || !isset($existingTables[self::t($refTable)])) {
                continue;
            }
            self::applyOrCount(
                $mode, $logs, $handle, $table,
                '`'.bqSQL($column).'` NOT IN (SELECT `'.bqSQL($refColumn).'` FROM `'.bqSQL(self::t($refTable)).'`)',
                'row(s) pointing at a deleted `'.$refTable.'`'
            );
        }

        // Any *_lang table: rows with no parent row, and rows for a deleted language.
        foreach ($db->executeS('SHOW TABLES LIKE "'.preg_replace('/([%_])/', '\\$1', _DB_PREFIX_).'%_\\_lang"') as $row) {
            $physicalLangTable = current($row);
            $table = preg_replace('/^'._DB_PREFIX_.'/', '', str_replace('_lang', '', $physicalLangTable));
            $idColumn = 'id_'.$table;

            self::applyOrCount(
                $mode, $logs, $handle, $table.'_lang',
                '`'.bqSQL($idColumn).'` NOT IN (SELECT `'.bqSQL($idColumn).'` FROM `'.bqSQL(self::t($table)).'`)',
                'translation row(s) with no matching `'.$table.'`'
            );
            self::applyOrCount(
                $mode, $logs, $handle, $table.'_lang',
                '`id_lang` NOT IN (SELECT `id_lang` FROM `'.bqSQL(self::t('lang')).'`)',
                'translation row(s) in a deleted language'
            );
        }

        // Any *_shop table: rows with no parent row, and rows for a deleted shop.
        foreach ($db->executeS('SHOW TABLES LIKE "'.preg_replace('/([%_])/', '\\$1', _DB_PREFIX_).'%_\\_shop"') as $row) {
            $physicalShopTable = current($row);
            if ($physicalShopTable === self::t('carrier_tax_rules_group_shop')) {
                continue;
            }
            $table = preg_replace('/^'._DB_PREFIX_.'/', '', str_replace('_shop', '', $physicalShopTable));
            $idColumn = 'id_'.$table;

            self::applyOrCount(
                $mode, $logs, $handle, $table.'_shop',
                '`'.bqSQL($idColumn).'` NOT IN (SELECT `'.bqSQL($idColumn).'` FROM `'.bqSQL(self::t($table)).'`)',
                'per-shop row(s) with no matching `'.$table.'`'
            );
            self::applyOrCount(
                $mode, $logs, $handle, $table.'_shop',
                '`id_shop` NOT IN (SELECT `id_shop` FROM `'.bqSQL(self::t('shop')).'`)',
                'row(s) belonging to a deleted shop'
            );
        }

        self::applyOrCount(
            $mode, $logs, $handle, 'stock_available',
            '`id_shop` NOT IN (SELECT `id_shop` FROM `'.bqSQL(self::t('shop')).'`)
                AND `id_shop_group` NOT IN (SELECT `id_shop_group` FROM `'.bqSQL(self::t('shop_group')).'`)',
            'stock row(s) belonging to a deleted shop'
        );

        return $logs;
    }

    /*
     * ----------------------------------------------------------------
     * Housekeeping ("Clean & optimize"): abandoned carts, dead cart rules,
     * and re-numbering admin-menu positions left with gaps or duplicates.
     * ----------------------------------------------------------------
     */

    public static function runCleanAndOptimize($backup = true)
    {
        $handle = null;
        $backupFile = false;
        if ($backup) {
            [$backupFile, $handle] = self::openBackup('clean-and-optimize');
        }

        $logs = self::processCleanAndOptimize('apply', $handle);

        if ($handle) {
            gzclose($handle);
        }

        self::clearAllCaches();

        return ['logs' => $logs, 'backup_file' => $backupFile];
    }

    public static function previewCleanAndOptimize()
    {
        return self::processCleanAndOptimize('preview', null);
    }

    protected static function processCleanAndOptimize($mode, $handle)
    {
        $logs = [];

        self::applyOrCount(
            $mode, $logs, $handle, 'cart',
            '`id_cart` NOT IN (SELECT `id_cart` FROM `'.bqSQL(self::t('orders')).'`)
                AND `date_add` < "'.pSQL(date('Y-m-d', strtotime('-1 month'))).'"',
            'abandoned cart(s) older than 1 month with no order'
        );

        // onefee's cart-fee ledger: two configuration rows per fee line, keyed
        // by cart id and deleted only on specific cart events - so the carts
        // removed just above (or by anything else) leave theirs behind, and
        // PrestaShop loads the whole configuration table into memory on every
        // request. Placed right after the cart cleanup so freshly deleted
        // carts are reaped in the same pass. Only rows whose cart is gone
        // qualify: a live cart can be revived, and squaremeter prices from
        // these very rows.
        self::applyOrCount(
            $mode, $logs, $handle, 'configuration',
            self::orphanOnefeeLedgerWhere(),
            'orphaned onefee cart-fee configuration row(s) whose cart no longer exists'
        );

        self::applyOrCount(
            $mode, $logs, $handle, 'cart_rule',
            '(`active` = 0 OR `quantity` = 0 OR `date_to` < "'.pSQL(date('Y-m-d')).'")
                AND `date_add` < "'.pSQL(date('Y-m-d', strtotime('-1 month'))).'"',
            'inactive, exhausted or expired cart rule(s)'
        );

        if ($mode === 'apply') {
            $reordered = 0;
            $db = Db::getInstance();
            foreach ($db->executeS('SELECT DISTINCT id_parent FROM '.self::t('tab')) as $parent) {
                $children = $db->executeS(
                    'SELECT id_tab FROM '.self::t('tab').' WHERE id_parent = '.(int) $parent['id_parent'].'
                    ORDER BY IF(class_name IN ("AdminHome", "AdminDashboard"), 1, 2), position ASC'
                );
                $position = 1;
                foreach ($children as $child) {
                    $db->update('tab', ['position' => $position++], 'id_tab = '.(int) $child['id_tab'].' AND id_parent = '.(int) $parent['id_parent']);
                    $reordered++;
                }
            }
            if ($reordered) {
                $logs[] = ['table' => 'tab', 'description' => 'admin menu item(s) re-numbered into a gap-free order', 'count' => $reordered];
            }
        }

        return $logs;
    }

    /**
     * The WHERE selecting onefee's orphaned cart-fee ledger rows.
     *
     * A ledger name embeds its cart id right after one of two fixed prefixes
     * (onefee_attribute_id_{cart}_... or its _settings_ twin), so the id is
     * the first '_'-token after the prefix - both offsets are computed from
     * strlen() rather than written as magic numbers. The REGEXP guard admits
     * only well-formed ledger names, so the CAST can never turn a stray
     * configuration row into a deletable one. Public and side-effect free so
     * the test can pin its shape.
     *
     * @return string
     */
    public static function orphanOnefeeLedgerWhere()
    {
        $plain = 'onefee_attribute_id_';
        $settings = 'onefee_attribute_id_settings_';

        return '`name` REGEXP \'^onefee_attribute_id_(settings_)?[0-9]+_[0-9]+_[0-9]+_[0-9]+$\''
            .' AND CAST(SUBSTRING_INDEX(SUBSTRING(`name`,'
            .' IF(`name` LIKE \''.str_replace('_', '\\_', $settings).'%\', '.(strlen($settings) + 1).', '.(strlen($plain) + 1).')'
            .'), \'_\', 1) AS UNSIGNED)'
            .' NOT IN (SELECT `id_cart` FROM `'.bqSQL(self::t('cart')).'`)';
    }

    /*
     * ----------------------------------------------------------------
     * Orphaned cart data
     *
     * Two kinds of cart rows that raw cart queries still count but no valid
     * cart line stands behind:
     *  A) customizations still marked in_cart whose product has no live
     *     customization field left (customization was switched off later);
     *  B) cart lines stored against cart id 0, which no real cart can have
     *     because cart ids start at 1 (squaremeter's phantom-cart bug wrote
     *     these for every new visitor).
     * A cart that already became an order is never touched: its
     * customization is part of that order's record, so it is reported for
     * manual review instead. Preview and apply both start from
     * findCartOrphans(), so the two can never disagree.
     * ----------------------------------------------------------------
     */

    /**
     * Pattern A detection. NOT EXISTS instead of LEFT JOIN + GROUP BY keeps
     * it valid under ONLY_FULL_GROUP_BY. $softDelete adds the is_deleted
     * filter on cores whose customization_field has that column (1.7.2
     * does not) - there, removing a field only flags it, so a product
     * whose fields are all flagged has none left either.
     *
     * @param bool $softDelete
     *
     * @return string
     */
    public static function orphanCustomizationSql($softDelete)
    {
        return 'SELECT c.`id_customization`, c.`id_cart`, c.`id_product`, c.`id_product_attribute`,
                (SELECT MIN(cp.`date_add`) FROM `'.bqSQL(self::t('cart_product')).'` cp
                    WHERE cp.`id_cart` = c.`id_cart` AND cp.`id_customization` = c.`id_customization`) AS date_add
            FROM `'.bqSQL(self::t('customization')).'` c
            WHERE c.`in_cart` = 1
                AND NOT EXISTS (SELECT 1 FROM `'.bqSQL(self::t('customization_field')).'` cf
                    WHERE cf.`id_product` = c.`id_product`'.($softDelete ? ' AND cf.`is_deleted` = 0' : '').')
            ORDER BY c.`id_cart`, c.`id_customization`';
    }

    /**
     * Pattern B. `cart_product`.`id_cart` is NOT NULL in every supported
     * core, so 0 is the only invalid value it can hold.
     *
     * @return string
     */
    public static function phantomCartLineWhere()
    {
        return '`id_cart` = 0';
    }

    protected static function hasColumn($table, $column)
    {
        return (bool) Db::getInstance()->executeS(
            'SHOW COLUMNS FROM `'.bqSQL(self::t($table)).'` LIKE \''.pSQL($column).'\''
        );
    }

    /**
     * @return array{customizations:array,skipped:array,phantom:array,phantom_count:int}
     */
    public static function findCartOrphans()
    {
        $db = Db::getInstance();
        $customizations = $db->executeS(self::orphanCustomizationSql(self::hasColumn('customization_field', 'is_deleted'))) ?: [];

        $ordersByCart = [];
        $cartIds = array_unique(array_map('intval', array_column($customizations, 'id_cart')));
        if ($cartIds) {
            $orders = $db->executeS(
                'SELECT `id_order`, `id_cart` FROM `'.bqSQL(self::t('orders')).'` WHERE `id_cart` IN ('.implode(',', $cartIds).')'
            ) ?: [];
            foreach ($orders as $order) {
                $ordersByCart[(int) $order['id_cart']][] = (int) $order['id_order'];
            }
        }

        $safe = [];
        $skipped = [];
        foreach ($customizations as $row) {
            if (isset($ordersByCart[(int) $row['id_cart']])) {
                $row['id_orders'] = $ordersByCart[(int) $row['id_cart']];
                $skipped[] = $row;
            } else {
                $safe[] = $row;
            }
        }

        $cartProduct = bqSQL(self::t('cart_product'));

        return [
            'customizations' => $safe,
            'skipped' => $skipped,
            'phantom' => $db->executeS(
                'SELECT `id_cart`, `id_product`, `id_product_attribute`, `id_customization`, `quantity`, `date_add`
                FROM `'.$cartProduct.'` WHERE '.self::phantomCartLineWhere().'
                ORDER BY `date_add` DESC LIMIT '.(int) self::CART_ORPHANS_PREVIEW_LIMIT
            ) ?: [],
            'phantom_count' => (int) $db->getValue('SELECT COUNT(*) FROM `'.$cartProduct.'` WHERE '.self::phantomCartLineWhere()),
        ];
    }

    /**
     * Deletes both patterns in one transaction, child rows first. On any
     * failure everything is rolled back (PrestaShop's tables are InnoDB by
     * default; a MyISAM table would ignore the rollback). Rows belonging to
     * a cart with an order are left in place and returned as 'skipped'.
     *
     * @param bool $backup
     * @param string $trigger 'manual' or 'scheduled', recorded in the log
     *
     * @return array{logs:array,backup_file:string|false,skipped:array,removed_customizations:int,removed_phantom:int,error:string|null}
     */
    public static function runCartOrphanCleanup($backup = true, $trigger = 'manual')
    {
        $found = self::findCartOrphans();
        $ids = array_map('intval', array_column($found['customizations'], 'id_customization'));

        $handle = null;
        $backupFile = false;
        if ($backup) {
            [$backupFile, $handle] = self::openBackup('cart-orphans');
        }

        $db = Db::getInstance();
        $logsA = [];
        $logsB = [];
        $error = null;

        try {
            $ok = (bool) $db->execute('START TRANSACTION');
            if ($ok && $ids) {
                $idList = implode(',', $ids);
                $ok = self::applyOrCount('apply', $logsA, $handle, 'customized_data', '`id_customization` IN ('.$idList.')', 'customized value(s) of an orphaned customization')
                    && self::applyOrCount('apply', $logsA, $handle, 'customization', '`id_customization` IN ('.$idList.')', 'orphaned customization(s) whose product has no customization field left')
                    && self::applyOrCount('apply', $logsA, $handle, 'cart_product', '`id_customization` IN ('.$idList.')', 'cart line(s) holding an orphaned customization');
            }
            $ok = $ok && self::applyOrCount('apply', $logsB, $handle, 'cart_product', self::phantomCartLineWhere(), 'phantom cart line(s) stored against cart id 0');
            if (!$ok) {
                $error = (string) $db->getMsgError();
            }
        } catch (Throwable $e) {
            $ok = false;
            $error = $e->getMessage();
        }

        $db->execute($ok ? 'COMMIT' : 'ROLLBACK');

        if ($handle) {
            gzclose($handle);
        }

        $result = [
            'logs' => $ok ? array_merge($logsA, $logsB) : [],
            'backup_file' => $backupFile,
            'skipped' => $found['skipped'],
            'removed_customizations' => $ok ? self::countLogged($logsA, 'customization') : 0,
            'removed_phantom' => $ok ? self::countLogged($logsB, 'cart_product') : 0,
            'error' => $ok ? null : ($error !== '' ? $error : 'unknown database error'),
        ];

        self::logCartOrphanRun($trigger, $result, $logsA);

        return $result;
    }

    protected static function countLogged(array $logs, $table)
    {
        $count = 0;
        foreach ($logs as $log) {
            if ($log['table'] === $table) {
                $count += (int) $log['count'];
            }
        }

        return $count;
    }

    /**
     * One Advanced Parameters > Logs entry per run that changed or skipped
     * something. A run that only repeats the same skipped carts is written
     * once (allowDuplicate false), so a daily schedule cannot flood the log;
     * every run that deletes rows is written every time.
     */
    protected static function logCartOrphanRun($trigger, array $result, array $logsA)
    {
        if ($result['error'] === null && !$result['logs'] && !$result['skipped']) {
            return;
        }

        $parts = [];
        if ($result['error'] !== null) {
            $parts[] = 'failed and rolled back, nothing deleted: '.$result['error'];
        } else {
            $byTable = [];
            foreach ($logsA as $log) {
                $byTable[] = $log['table'].' '.(int) $log['count'];
            }
            $parts[] = $result['removed_customizations'].' orphaned customization(s) removed'.($byTable ? ' ('.implode(', ', $byTable).' rows)' : '');
            $parts[] = $result['removed_phantom'].' phantom cart line(s) with id_cart 0 removed';
        }

        if ($result['skipped']) {
            $carts = [];
            foreach ($result['skipped'] as $row) {
                $carts[(int) $row['id_cart']] = 'cart #'.(int) $row['id_cart'].' (order #'.implode(', #', $row['id_orders']).')';
            }
            $shown = array_slice($carts, 0, 20);
            $parts[] = 'skipped, linked order, review manually: '.implode('; ', $shown)
                .(count($carts) > count($shown) ? '; and '.(count($carts) - count($shown)).' more cart(s)' : '');
        }

        if ($result['backup_file']) {
            $parts[] = 'backup '.$result['backup_file'];
        }

        PrestaShopLogger::addLog(
            'PrestaCleaner orphaned cart data, '.$trigger.' run: '.implode('. ', $parts).'.',
            $result['error'] !== null ? 3 : 1,
            null,
            'PrestaCleaner',
            null,
            $result['error'] !== null || (bool) $result['logs']
        );
    }

    /**
     * Runs a DELETE (optionally backing up the matching rows first) in
     * 'apply' mode, or a COUNT(*) of the same condition in 'preview' mode -
     * the two modes can never disagree because they share this one method.
     * Returns false only when the DELETE itself failed, for callers that
     * run several steps inside one transaction.
     */
    protected static function applyOrCount($mode, array &$logs, $handle, $table, $whereSql, $description)
    {
        if ($mode === 'preview') {
            $count = (int) Db::getInstance()->getValue(
                'SELECT COUNT(*) FROM `'.bqSQL(self::t($table)).'` WHERE '.$whereSql
            );
            if ($count) {
                $logs[] = ['table' => $table, 'description' => $description, 'count' => $count];
            }

            return true;
        }

        if ($handle) {
            self::writeTableRowsToBackup($handle, $table, $whereSql);
        }

        if (!Db::getInstance()->execute('DELETE FROM `'.bqSQL(self::t($table)).'` WHERE '.$whereSql)) {
            return false;
        }

        $affected = Db::getInstance()->Affected_rows();
        if ($affected) {
            $logs[] = ['table' => $table, 'description' => $description, 'count' => $affected];
        }

        return true;
    }

    /**
     * Orders the ~110 known table relationships so a table is only cleaned
     * up AFTER every table it depends on has already been cleaned - a plain
     * bubble sort is plenty fast for a one-time, occasional, ~110-row list.
     * Capped so a future bad entry (an accidental dependency cycle) can
     * never turn into an infinite loop; it just stops sorting further.
     */
    protected static function sortByDependency(array $rules)
    {
        $size = count($rules);
        $maxPasses = $size * $size;
        $pass = 0;
        $sorted = false;

        while (!$sorted && $pass < $maxPasses) {
            $sorted = true;
            for ($i = 0; $i < $size - 1; ++$i) {
                for ($j = $i + 1; $j < $size; ++$j) {
                    if ($rules[$i][2] === $rules[$j][0]) {
                        [$rules[$i], $rules[$j]] = [$rules[$j], $rules[$i]];
                        $sorted = false;
                    }
                }
            }
            $pass++;
        }

        return $rules;
    }

    protected static function clearAllCaches()
    {
        $indexStub = file_exists(_PS_TMP_IMG_DIR_.'index.php') ? file_get_contents(_PS_TMP_IMG_DIR_.'index.php') : '';
        Tools::deleteDirectory(_PS_TMP_IMG_DIR_, false);
        file_put_contents(_PS_TMP_IMG_DIR_.'index.php', $indexStub);
        Context::getContext()->smarty->clearAllCache();
    }

    /**
     * 0 => DELETE FROM __table__, 1 => __column__, 2 => NOT IN __refTable__,
     * 3 => __refColumn__, 4 => optional module name (skipped if not installed).
     */
    protected static function getCheckAndFixQueries()
    {
        return [
            ['access', 'id_profile', 'profile', 'id_profile'],
            ['accessory', 'id_product_1', 'product', 'id_product'],
            ['accessory', 'id_product_2', 'product', 'id_product'],
            ['address_format', 'id_country', 'country', 'id_country'],
            ['attribute', 'id_attribute_group', 'attribute_group', 'id_attribute_group'],
            ['carrier_group', 'id_carrier', 'carrier', 'id_carrier'],
            ['carrier_group', 'id_group', 'group', 'id_group'],
            ['carrier_zone', 'id_carrier', 'carrier', 'id_carrier'],
            ['carrier_zone', 'id_zone', 'zone', 'id_zone'],
            ['cart_cart_rule', 'id_cart', 'cart', 'id_cart'],
            ['cart_product', 'id_cart', 'cart', 'id_cart'],
            ['cart_rule_carrier', 'id_cart_rule', 'cart_rule', 'id_cart_rule'],
            ['cart_rule_carrier', 'id_carrier', 'carrier', 'id_carrier'],
            ['cart_rule_combination', 'id_cart_rule_1', 'cart_rule', 'id_cart_rule'],
            ['cart_rule_combination', 'id_cart_rule_2', 'cart_rule', 'id_cart_rule'],
            ['cart_rule_country', 'id_cart_rule', 'cart_rule', 'id_cart_rule'],
            ['cart_rule_country', 'id_country', 'country', 'id_country'],
            ['cart_rule_group', 'id_cart_rule', 'cart_rule', 'id_cart_rule'],
            ['cart_rule_group', 'id_group', 'group', 'id_group'],
            ['cart_rule_lang', 'id_cart_rule', 'cart_rule', 'id_cart_rule'],
            ['cart_rule_lang', 'id_lang', 'lang', 'id_lang'],
            ['cart_rule_product_rule_group', 'id_cart_rule', 'cart_rule', 'id_cart_rule'],
            ['cart_rule_product_rule', 'id_product_rule_group', 'cart_rule_product_rule_group', 'id_product_rule_group'],
            ['cart_rule_product_rule_value', 'id_product_rule', 'cart_rule_product_rule', 'id_product_rule'],
            ['category_group', 'id_category', 'category', 'id_category'],
            ['category_group', 'id_group', 'group', 'id_group'],
            ['category_product', 'id_category', 'category', 'id_category'],
            ['category_product', 'id_product', 'product', 'id_product'],
            ['cms', 'id_cms_category', 'cms_category', 'id_cms_category'],
            ['cms_block', 'id_cms_category', 'cms_category', 'id_cms_category', 'blockcms'],
            ['cms_block_page', 'id_cms', 'cms', 'id_cms', 'blockcms'],
            ['cms_block_page', 'id_cms_block', 'cms_block', 'id_cms_block', 'blockcms'],
            ['connections', 'id_shop_group', 'shop_group', 'id_shop_group'],
            ['connections', 'id_shop', 'shop', 'id_shop'],
            ['connections_page', 'id_connections', 'connections', 'id_connections'],
            ['connections_page', 'id_page', 'page', 'id_page'],
            ['connections_source', 'id_connections', 'connections', 'id_connections'],
            ['customer', 'id_shop_group', 'shop_group', 'id_shop_group'],
            ['customer', 'id_shop', 'shop', 'id_shop'],
            ['customer_group', 'id_group', 'group', 'id_group'],
            ['customer_group', 'id_customer', 'customer', 'id_customer'],
            ['customer_message', 'id_customer_thread', 'customer_thread', 'id_customer_thread'],
            ['customer_thread', 'id_shop', 'shop', 'id_shop'],
            ['customization', 'id_cart', 'cart', 'id_cart'],
            ['customization_field', 'id_product', 'product', 'id_product'],
            ['customized_data', 'id_customization', 'customization', 'id_customization'],
            ['delivery', 'id_shop', 'shop', 'id_shop'],
            ['delivery', 'id_shop_group', 'shop_group', 'id_shop_group'],
            ['delivery', 'id_carrier', 'carrier', 'id_carrier'],
            ['delivery', 'id_zone', 'zone', 'id_zone'],
            ['editorial', 'id_shop', 'shop', 'id_shop', 'editorial'],
            ['favorite_product', 'id_product', 'product', 'id_product', 'favoriteproducts'],
            ['favorite_product', 'id_customer', 'customer', 'id_customer', 'favoriteproducts'],
            ['favorite_product', 'id_shop', 'shop', 'id_shop', 'favoriteproducts'],
            ['feature_product', 'id_feature', 'feature', 'id_feature'],
            ['feature_product', 'id_product', 'product', 'id_product'],
            ['feature_value', 'id_feature', 'feature', 'id_feature'],
            ['group_reduction', 'id_group', 'group', 'id_group'],
            ['group_reduction', 'id_category', 'category', 'id_category'],
            ['homeslider', 'id_shop', 'shop', 'id_shop', 'homeslider'],
            ['homeslider', 'id_homeslider_slides', 'homeslider_slides', 'id_homeslider_slides', 'homeslider'],
            ['hook_module', 'id_hook', 'hook', 'id_hook'],
            ['hook_module', 'id_module', 'module', 'id_module'],
            ['hook_module_exceptions', 'id_hook', 'hook', 'id_hook'],
            ['hook_module_exceptions', 'id_module', 'module', 'id_module'],
            ['hook_module_exceptions', 'id_shop', 'shop', 'id_shop'],
            ['image', 'id_product', 'product', 'id_product'],
            ['message', 'id_cart', 'cart', 'id_cart'],
            ['message_readed', 'id_message', 'message', 'id_message'],
            ['message_readed', 'id_employee', 'employee', 'id_employee'],
            ['module_access', 'id_profile', 'profile', 'id_profile'],
            ['module_country', 'id_module', 'module', 'id_module'],
            ['module_country', 'id_country', 'country', 'id_country'],
            ['module_country', 'id_shop', 'shop', 'id_shop'],
            ['module_currency', 'id_module', 'module', 'id_module'],
            ['module_currency', 'id_currency', 'currency', 'id_currency'],
            ['module_currency', 'id_shop', 'shop', 'id_shop'],
            ['module_group', 'id_module', 'module', 'id_module'],
            ['module_group', 'id_group', 'group', 'id_group'],
            ['module_group', 'id_shop', 'shop', 'id_shop'],
            ['module_preference', 'id_employee', 'employee', 'id_employee'],
            ['orders', 'id_shop', 'shop', 'id_shop'],
            ['orders', 'id_shop_group', 'group_shop', 'id_shop_group'],
            ['order_carrier', 'id_order', 'orders', 'id_order'],
            ['order_cart_rule', 'id_order', 'orders', 'id_order'],
            ['order_detail', 'id_order', 'orders', 'id_order'],
            ['order_detail_tax', 'id_order_detail', 'order_detail', 'id_order_detail'],
            ['order_history', 'id_order', 'orders', 'id_order'],
            ['order_invoice', 'id_order', 'orders', 'id_order'],
            ['order_invoice_payment', 'id_order', 'orders', 'id_order'],
            ['order_invoice_tax', 'id_order_invoice', 'order_invoice', 'id_order_invoice'],
            ['order_return', 'id_order', 'orders', 'id_order'],
            ['order_return_detail', 'id_order_return', 'order_return', 'id_order_return'],
            ['order_slip', 'id_order', 'orders', 'id_order'],
            ['order_slip_detail', 'id_order_slip', 'order_slip', 'id_order_slip'],
            ['pack', 'id_product_pack', 'product', 'id_product'],
            ['pack', 'id_product_item', 'product', 'id_product'],
            ['page', 'id_page_type', 'page_type', 'id_page_type'],
            ['page_viewed', 'id_shop', 'shop', 'id_shop'],
            ['page_viewed', 'id_shop_group', 'shop_group', 'id_shop_group'],
            ['page_viewed', 'id_date_range', 'date_range', 'id_date_range'],
            ['product_attachment', 'id_attachment', 'attachment', 'id_attachment'],
            ['product_attachment', 'id_product', 'product', 'id_product'],
            ['product_attribute', 'id_product', 'product', 'id_product'],
            ['product_attribute_combination', 'id_product_attribute', 'product_attribute', 'id_product_attribute'],
            ['product_attribute_combination', 'id_attribute', 'attribute', 'id_attribute'],
            ['product_attribute_image', 'id_image', 'image', 'id_image'],
            ['product_attribute_image', 'id_product_attribute', 'product_attribute', 'id_product_attribute'],
            ['product_carrier', 'id_product', 'product', 'id_product'],
            ['product_carrier', 'id_shop', 'shop', 'id_shop'],
            ['product_carrier', 'id_carrier_reference', 'carrier', 'id_reference'],
            ['product_country_tax', 'id_product', 'product', 'id_product'],
            ['product_country_tax', 'id_country', 'country', 'id_country'],
            ['product_country_tax', 'id_tax', 'tax', 'id_tax'],
            ['product_download', 'id_product', 'product', 'id_product'],
            ['product_group_reduction_cache', 'id_product', 'product', 'id_product'],
            ['product_group_reduction_cache', 'id_group', 'group', 'id_group'],
            ['product_sale', 'id_product', 'product', 'id_product'],
            ['product_supplier', 'id_product', 'product', 'id_product'],
            ['product_supplier', 'id_supplier', 'supplier', 'id_supplier'],
            ['product_tag', 'id_product', 'product', 'id_product'],
            ['product_tag', 'id_tag', 'tag', 'id_tag'],
            ['range_price', 'id_carrier', 'carrier', 'id_carrier'],
            ['range_weight', 'id_carrier', 'carrier', 'id_carrier'],
            ['referrer_cache', 'id_referrer', 'referrer', 'id_referrer'],
            ['referrer_cache', 'id_connections_source', 'connections_source', 'id_connections_source'],
            ['search_index', 'id_product', 'product', 'id_product'],
            ['search_word', 'id_lang', 'lang', 'id_lang'],
            ['search_word', 'id_shop', 'shop', 'id_shop'],
            ['shop_url', 'id_shop', 'shop', 'id_shop'],
            ['specific_price_priority', 'id_product', 'product', 'id_product'],
            ['stock', 'id_warehouse', 'warehouse', 'id_warehouse'],
            ['stock', 'id_product', 'product', 'id_product'],
            ['stock_available', 'id_product', 'product', 'id_product'],
            ['stock_mvt', 'id_stock', 'stock', 'id_stock'],
            ['tab_module_preference', 'id_employee', 'employee', 'id_employee'],
            ['tab_module_preference', 'id_tab', 'tab', 'id_tab'],
            ['tax_rule', 'id_country', 'country', 'id_country'],
            ['warehouse_carrier', 'id_warehouse', 'warehouse', 'id_warehouse'],
            ['warehouse_carrier', 'id_carrier', 'carrier', 'id_carrier'],
            ['warehouse_product_location', 'id_product', 'product', 'id_product'],
            ['warehouse_product_location', 'id_warehouse', 'warehouse', 'id_warehouse'],
        ];
    }

    /*
     * ----------------------------------------------------------------
     * Catalog / sales truncation - the only genuinely irreversible actions.
     * Never scheduled, never triggered from the cron endpoint; only ever
     * reachable through getContent() after the type-to-confirm check below.
     * ----------------------------------------------------------------
     */

    public static function previewTruncate($case)
    {
        $tables = $case === 'catalog' ? self::getCatalogRelatedTables() : self::getSalesRelatedTables();
        $rows = [];

        foreach ($tables as $table) {
            $count = (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM `'.bqSQL(self::t($table)).'`');
            if ($count) {
                $rows[] = ['table' => $table, 'count' => $count];
            }
        }

        return $rows;
    }

    public static function runTruncate($case, $backup = true)
    {
        $backupFile = false;
        if ($backup) {
            $tables = $case === 'catalog' ? self::getCatalogRelatedTables() : self::getSalesRelatedTables();
            $backupFile = self::backupFullTables($tables, 'truncate-'.$case);
        }

        $db = Db::getInstance();
        $db->execute('SET FOREIGN_KEY_CHECKS = 0');

        if ($case === 'catalog') {
            self::truncateCatalog($db);
        } else {
            self::truncateSales($db);
        }

        $db->execute('SET FOREIGN_KEY_CHECKS = 1');
        self::clearAllCaches();

        return $backupFile;
    }

    protected static function truncateCatalog(Db $db)
    {
        $homeIds = array_map('intval', (array) Configuration::getMultiShopValues('PS_HOME_CATEGORY'));
        $rootIds = array_map('intval', (array) Configuration::getMultiShopValues('PS_ROOT_CATEGORY'));
        $keepIds = array_filter(array_unique(array_merge($homeIds, $rootIds)));
        $keepList = $keepIds ? implode(',', $keepIds) : '0';

        foreach (['category', 'category_lang', 'category_shop', 'category_group'] as $table) {
            $db->execute('DELETE FROM `'.bqSQL(self::t($table)).'` WHERE id_category NOT IN ('.$keepList.')');
        }
        if ($keepIds) {
            $db->execute('ALTER TABLE `'.bqSQL(self::t('category')).'` AUTO_INCREMENT = '.(1 + max($keepIds)));
        }

        foreach (self::getCatalogRelatedTables() as $table) {
            $db->execute('TRUNCATE TABLE `'.bqSQL(self::t($table)).'`');
        }
        $db->execute('DELETE FROM `'.bqSQL(self::t('address')).'` WHERE id_manufacturer > 0 OR id_supplier > 0 OR id_warehouse > 0');

        self::deleteImagesMatching(_PS_CAT_IMG_DIR_);
        Image::deleteAllImages(_PS_PROD_IMG_DIR_);
        if (!file_exists(_PS_PROD_IMG_DIR_)) {
            @mkdir(_PS_PROD_IMG_DIR_);
        }
        self::deleteImagesMatching(_PS_MANU_IMG_DIR_);
        self::deleteImagesMatching(_PS_SUPP_IMG_DIR_);
    }

    protected static function deleteImagesMatching($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $file) {
            if (preg_match('/^[0-9]+(-.*)?\.jpg$/', $file)) {
                @unlink($dir.$file);
            }
        }
    }

    protected static function truncateSales(Db $db)
    {
        $tables = self::getSalesRelatedTables();

        $moduleTables = [
            'sekeywords' => ['sekeyword'],
            'pagesnotfound' => ['pagenotfound'],
            'paypal' => ['paypal_customer', 'paypal_order'],
        ];
        foreach ($moduleTables as $module => $extraTables) {
            if (Module::isInstalled($module)) {
                $tables = array_merge($tables, $extraTables);
            }
        }

        foreach ($tables as $table) {
            $db->execute('TRUNCATE TABLE `'.bqSQL(self::t($table)).'`');
        }
        $db->execute('DELETE FROM `'.bqSQL(self::t('address')).'` WHERE id_customer > 0');
        $db->execute(
            'UPDATE `'.bqSQL(self::t('employee')).'` SET id_last_order = 0, id_last_customer_message = 0, id_last_customer = 0'
        );
    }

    protected static function getCatalogRelatedTables()
    {
        return [
            'product', 'product_shop', 'product_lang', 'category_product', 'product_tag', 'tag',
            'image', 'image_lang', 'image_shop', 'product_carrier', 'cart_product', 'product_attachment',
            'product_country_tax', 'product_download', 'product_group_reduction_cache', 'product_sale',
            'product_supplier', 'warehouse_product_location', 'supply_order_detail',
            'attribute', 'attribute_impact', 'attribute_lang', 'attribute_group', 'attribute_group_lang',
            'attribute_group_shop', 'attribute_shop', 'product_attribute', 'product_attribute_shop',
            'product_attribute_combination', 'product_attribute_image',
            'manufacturer', 'manufacturer_lang', 'manufacturer_shop', 'supplier', 'supplier_lang', 'supplier_shop',
            'customization', 'customization_field', 'customization_field_lang', 'customized_data',
            'feature', 'feature_lang', 'feature_product', 'feature_shop', 'feature_value', 'feature_value_lang',
            'pack', 'search_index', 'search_word', 'alias',
            'specific_price', 'specific_price_priority', 'specific_price_rule',
            'specific_price_rule_condition', 'specific_price_rule_condition_group',
            'stock', 'stock_available', 'stock_mvt', 'warehouse',
        ];
    }

    protected static function getSalesRelatedTables()
    {
        return [
            'customer', 'cart', 'cart_product', 'connections', 'connections_page', 'connections_source',
            'customer_group', 'customer_message', 'customer_message_sync_imap', 'customer_thread', 'guest',
            'mail', 'message', 'message_readed', 'orders', 'order_carrier', 'order_cart_rule', 'order_detail',
            'order_detail_tax', 'order_history', 'order_invoice', 'order_invoice_payment', 'order_invoice_tax',
            'order_message', 'order_message_lang', 'order_payment', 'order_return', 'order_return_detail',
            'order_slip', 'order_slip_detail', 'page', 'page_type', 'page_viewed', 'product_sale', 'referrer_cache',
        ];
    }

    /*
     * ----------------------------------------------------------------
     * Delete selected orders - a scoped alternative to resetting every
     * order: the admin searches/picks specific orders (stray test
     * transactions, for example) and only those are removed. Reuses the
     * exact same order/child-table relationships already known from
     * getCheckAndFixQueries(), cleaned up in child-first order, plus the
     * two things that table alone can't express (order_payment links to
     * orders by `order_reference`, not `id_order`; employee "last order"
     * shortcut columns).
     * ----------------------------------------------------------------
     */

    public static function sanitizeOrderIds($raw)
    {
        $ids = array_map('intval', (array) $raw);
        $ids = array_filter($ids, function ($id) {
            return $id > 0;
        });

        return array_values(array_unique($ids));
    }

    /**
     * @return array{rows:array,total:int,page:int,pages:int}
     */
    public static function queryFilteredOrders(array $filters, $page, $perPage = 20)
    {
        $where = ['1 = 1'];

        if ($filters['search'] !== '') {
            if (Validate::isUnsignedId($filters['search'])) {
                $where[] = 'o.id_order = '.(int) $filters['search'];
            } else {
                $where[] = 'o.reference LIKE "%'.pSQL($filters['search']).'%"';
            }
        }
        if ((int) $filters['status'] > 0) {
            $where[] = 'o.current_state = '.(int) $filters['status'];
        }
        if ($filters['date_from'] !== '' && Validate::isDate($filters['date_from'])) {
            $where[] = 'o.date_add >= "'.pSQL($filters['date_from']).' 00:00:00"';
        }
        if ($filters['date_to'] !== '' && Validate::isDate($filters['date_to'])) {
            $where[] = 'o.date_add <= "'.pSQL($filters['date_to']).' 23:59:59"';
        }
        $whereSql = implode(' AND ', $where);

        $total = (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM `'.bqSQL(self::t('orders')).'` o WHERE '.$whereSql);

        $perPage = max(1, (int) $perPage);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min((int) $page, $pages));
        $offset = ($page - 1) * $perPage;
        $idLang = (int) Context::getContext()->language->id;

        $rows = Db::getInstance()->executeS(
            'SELECT o.id_order, o.reference, o.date_add, o.total_paid, o.id_currency, o.current_state,
                    osl.name AS status, CONCAT(c.firstname, " ", c.lastname) AS customer_name, c.email
             FROM `'.bqSQL(self::t('orders')).'` o
             LEFT JOIN `'.bqSQL(self::t('customer')).'` c ON c.id_customer = o.id_customer
             LEFT JOIN `'.bqSQL(self::t('order_state_lang')).'` osl ON osl.id_order_state = o.current_state AND osl.id_lang = '.$idLang.'
             WHERE '.$whereSql.'
             ORDER BY o.id_order DESC
             LIMIT '.$perPage.' OFFSET '.$offset
        );

        return ['rows' => $rows ?: [], 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    public static function previewDeleteOrders(array $orderIds)
    {
        $orderIds = self::sanitizeOrderIds($orderIds);
        if (!$orderIds) {
            return [];
        }

        return self::processDeleteOrders('preview', implode(',', $orderIds), null);
    }

    public static function runDeleteOrders(array $orderIds, $backup = true)
    {
        $orderIds = self::sanitizeOrderIds($orderIds);
        if (!$orderIds) {
            return ['logs' => [], 'backup_file' => false, 'deleted' => 0];
        }
        $idList = implode(',', $orderIds);

        $references = array_column(
            Db::getInstance()->executeS('SELECT DISTINCT reference FROM `'.bqSQL(self::t('orders')).'` WHERE id_order IN ('.$idList.')'),
            'reference'
        );

        $handle = null;
        $backupFile = false;
        if ($backup) {
            [$backupFile, $handle] = self::openBackup('delete-orders');
            if ($handle && $references) {
                self::writeTableRowsToBackup($handle, 'order_payment', self::orderPaymentWhere($references));
            }
        }

        $logs = self::processDeleteOrders('apply', $idList, $handle);

        if ($handle) {
            gzclose($handle);
        }

        // Only once the orders themselves are gone can we tell whether a shared
        // payment reference (multi-package orders) still belongs to a survivor.
        if ($references) {
            Db::getInstance()->execute(
                'DELETE FROM `'.bqSQL(self::t('order_payment')).'` WHERE '.self::orderPaymentWhere($references).'
                    AND order_reference NOT IN (SELECT reference FROM `'.bqSQL(self::t('orders')).'`)'
            );
        }
        Db::getInstance()->execute('UPDATE `'.bqSQL(self::t('employee')).'` SET id_last_order = 0 WHERE id_last_order IN ('.$idList.')');

        return ['logs' => $logs, 'backup_file' => $backupFile, 'deleted' => count($orderIds)];
    }

    protected static function orderPaymentWhere(array $references)
    {
        if (!$references) {
            return '1 = 0';
        }
        $quoted = array_map(function ($ref) {
            return "'".pSQL($ref)."'";
        }, $references);

        return 'order_reference IN ('.implode(',', $quoted).')';
    }

    protected static function processDeleteOrders($mode, $idList, $handle)
    {
        $logs = [];
        $orderDetail = bqSQL(self::t('order_detail'));
        $orderInvoice = bqSQL(self::t('order_invoice'));
        $orderReturn = bqSQL(self::t('order_return'));
        $orderSlip = bqSQL(self::t('order_slip'));

        self::applyOrCount($mode, $logs, $handle, 'order_detail_tax',
            'id_order_detail IN (SELECT id_order_detail FROM `'.$orderDetail.'` WHERE id_order IN ('.$idList.'))',
            'order line tax row(s)');
        self::applyOrCount($mode, $logs, $handle, 'order_invoice_tax',
            'id_order_invoice IN (SELECT id_order_invoice FROM `'.$orderInvoice.'` WHERE id_order IN ('.$idList.'))',
            'invoice tax row(s)');
        self::applyOrCount($mode, $logs, $handle, 'order_return_detail',
            'id_order_return IN (SELECT id_order_return FROM `'.$orderReturn.'` WHERE id_order IN ('.$idList.'))',
            'merchandise return line(s)');
        self::applyOrCount($mode, $logs, $handle, 'order_slip_detail',
            'id_order_slip IN (SELECT id_order_slip FROM `'.$orderSlip.'` WHERE id_order IN ('.$idList.'))',
            'credit slip line(s)');

        foreach ([
            'order_detail' => 'order line(s)',
            'order_history' => 'status history entrie(s)',
            'order_carrier' => 'carrier/shipping row(s)',
            'order_cart_rule' => 'applied voucher(s)',
            'order_invoice' => 'invoice(s)',
            'order_invoice_payment' => 'invoice payment row(s)',
            'order_return' => 'merchandise return(s)',
            'order_slip' => 'credit slip(s)',
            'message' => 'order message(s)',
        ] as $table => $description) {
            self::applyOrCount($mode, $logs, $handle, $table, 'id_order IN ('.$idList.')', $description);
        }

        self::applyOrCount($mode, $logs, $handle, 'orders', 'id_order IN ('.$idList.')', 'order(s) permanently removed');

        return $logs;
    }

    /*
     * ----------------------------------------------------------------
     * Health score: a real, computed snapshot (never a static claim) shown
     * at the top of the configure page so the merchant sees at a glance
     * whether anything actually needs attention.
     * ----------------------------------------------------------------
     */

    public static function computeHealthReport()
    {
        $db = Db::getInstance();
        $score = 100;
        $reasons = [];

        $orphanRows = 0;
        foreach (self::previewCheckAndFix() as $row) {
            $orphanRows += $row['count'];
        }
        if ($orphanRows > 0) {
            $penalty = min(30, (int) ceil($orphanRows / 50));
            $score -= $penalty;
            $reasons[] = ['level' => 'warning', 'text' => sprintf('%d orphan database row(s) found - run "Check & fix".', $orphanRows)];
        }

        $abandonedCarts = (int) $db->getValue(
            'SELECT COUNT(*) FROM `'.bqSQL(self::t('cart')).'` WHERE id_cart NOT IN (SELECT id_cart FROM `'.bqSQL(self::t('orders')).'`)
                AND date_add < "'.pSQL(date('Y-m-d', strtotime('-1 month'))).'"'
        );
        if ($abandonedCarts > 0) {
            $score -= min(15, (int) ceil($abandonedCarts / 100));
            $reasons[] = ['level' => 'info', 'text' => sprintf('%d abandoned cart(s) older than a month - "Clean & optimize" will remove them.', $abandonedCarts)];
        }

        $deadCartRules = (int) $db->getValue(
            'SELECT COUNT(*) FROM `'.bqSQL(self::t('cart_rule')).'`
                WHERE (active = 0 OR quantity = 0 OR date_to < "'.pSQL(date('Y-m-d')).'")
                AND date_add < "'.pSQL(date('Y-m-d', strtotime('-1 month'))).'"'
        );
        if ($deadCartRules > 0) {
            $score -= min(10, (int) ceil($deadCartRules / 20));
            $reasons[] = ['level' => 'info', 'text' => sprintf('%d expired or exhausted cart rule(s) can be cleared.', $deadCartRules)];
        }

        $tmpImageBytes = 0;
        if (is_dir(_PS_TMP_IMG_DIR_)) {
            foreach (glob(_PS_TMP_IMG_DIR_.'*') ?: [] as $file) {
                if (is_file($file)) {
                    $tmpImageBytes += filesize($file);
                }
            }
        }
        if ($tmpImageBytes > 50 * 1024 * 1024) {
            $score -= 5;
            $reasons[] = ['level' => 'info', 'text' => sprintf('The image cache is using %s - "Check & fix" clears it.', self::formatBytes($tmpImageBytes))];
        }

        $backups = self::listBackups();
        if (!$backups) {
            $score -= 5;
            $reasons[] = ['level' => 'info', 'text' => 'No backup has been created yet - one is made automatically the next time you run an action with backup enabled.'];
        }

        if (!Configuration::get(self::CONF_AUTO_ENABLED)) {
            $reasons[] = ['level' => 'info', 'text' => 'Scheduled maintenance is off - housekeeping only happens when you click a button.'];
        }

        $engineWarning = (int) $db->getValue(
            'SELECT COUNT(*) FROM information_schema.TABLES
                WHERE table_schema = DATABASE() AND table_name IN ("'.bqSQL(self::t('product')).'", "'.bqSQL(self::t('orders')).'")
                AND ENGINE != "InnoDB"'
        );
        if ($engineWarning > 0) {
            $score -= 10;
            $reasons[] = ['level' => 'warning', 'text' => 'The product/orders tables are not using InnoDB - referential-integrity issues are more likely to appear.'];
        }

        $score = max(0, min(100, $score));
        if ($score >= 90) {
            $label = 'Excellent';
        } elseif ($score >= 70) {
            $label = 'Good';
        } elseif ($score >= 40) {
            $label = 'Needs attention';
        } else {
            $label = 'Poor';
        }

        if (!$reasons) {
            $reasons[] = ['level' => 'success', 'text' => 'Nothing found - your store is clean.'];
        }

        return ['score' => $score, 'label' => $label, 'reasons' => $reasons];
    }

    /**
     * The live report runs ~110 COUNT queries plus a couple of table scans -
     * fine for an admin deliberately opening the configure page, too heavy
     * to redo on every single Dashboard view. Cache it in Configuration and
     * only recompute once it's older than $maxAgeSeconds (0 forces a fresh
     * computation - and still refreshes the cache for the dashboard widget).
     */
    public static function computeHealthReportCached($maxAgeSeconds)
    {
        $cached = json_decode((string) Configuration::get(self::CONF_HEALTH_CACHE), true);

        if ($maxAgeSeconds > 0 && is_array($cached) && isset($cached['computed_at'])
            && (time() - (int) $cached['computed_at']) < $maxAgeSeconds
        ) {
            return $cached;
        }

        try {
            $report = self::computeHealthReport();
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('PrestaCleaner health check: '.$e->getMessage(), 3);

            // A last-known-good number beats no number; only report "unavailable"
            // if there has never been a successful computation to fall back on.
            return (is_array($cached) && isset($cached['score'])) ? $cached : [
                'score' => null, 'label' => '', 'reasons' => [], 'error' => true, 'computed_at' => time(),
            ];
        }

        $report['computed_at'] = time();
        Configuration::updateGlobalValue(self::CONF_HEALTH_CACHE, json_encode($report));

        return $report;
    }

    protected static function formatBytes($bytes)
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return round($bytes, 1).' '.$units[$i];
    }

    /*
     * ----------------------------------------------------------------
     * Configuration page
     * ----------------------------------------------------------------
     */

    /**
     * One line pointing to the free MEG Venture Updates module, shown on the
     * configuration page until that module is installed. A static link only:
     * nothing is requested from megventure.com.
     */
    private function renderMvuNotice()
    {
        if (Module::isInstalled('megventureupdates')) {
            return '';
        }
        $iso = Tools::strtolower((string) $this->context->language->iso_code);
        if (!in_array($iso, array('en', 'tr', 'fr', 'es', 'de', 'it', 'nl', 'pl', 'pt'), true)) {
            $iso = 'en';
        }
        $this->context->smarty->assign(array(
            'mvu_notice_text' => $this->l('Get updates for this module in one click: install the free MEG Venture Updates module.'),
            'mvu_notice_link' => $this->l('How it works'),
            'mvu_notice_url' => 'https://megventure.com/' . $iso . '/content/17-module-updates',
        ));

        return $this->display(__FILE__, 'views/templates/admin/mvu_notice.tpl');
    }

    public function getContent()
    {
        require_once _PS_MODULE_DIR_ . 'prestacleaner/classes/MegVentureAdsWidget.php';
        require_once _PS_MODULE_DIR_ . 'prestacleaner/classes/MegVentureReviewNudge.php';

        // Rotate legacy Tools::passwdGen tokens before the page prints the cron URL.
        $rotatedCron = self::ensureStrongCronToken();

        // May redirect (review click) — before anything renders on purpose.
        $nudge = PrestaCleanerReviewNudge::handleRequest($this)
            . PrestaCleanerReviewNudge::render($this, $this->getConfigureUrl());
        $banner = $rotatedCron
            ? $this->alert('warning', $this->trans('A new scheduled-cleaning URL was generated because the previous secret used a weak generator. Update it wherever your old one was configured.', [], 'Modules.Prestacleaner.Admin'))
            : '';

        if (Tools::isSubmit('submitPrestacleanerSettings')) {
            $banner = $this->processSettings();
        } elseif (Tools::isSubmit('submitPrestacleanerTestReport')) {
            $banner = $this->processTestReport();
        } elseif (Tools::isSubmit('submitPrestacleanerRegenToken')) {
            $banner = $this->processRegenToken();
        } elseif (Tools::isSubmit('submitPrestacleanerDeleteBackup')) {
            $banner = $this->processDeleteBackup();
        } elseif (Tools::isSubmit('submitPreviewFix')) {
            $banner = $this->renderPreview('fix');
        } elseif (Tools::isSubmit('submitPreviewOptimize')) {
            $banner = $this->renderPreview('optimize');
        } elseif (Tools::isSubmit('submitPreviewTruncateCatalog')) {
            $banner = $this->renderPreview('truncate_catalog');
        } elseif (Tools::isSubmit('submitPreviewTruncateSales')) {
            $banner = $this->renderPreview('truncate_sales');
        } elseif (Tools::isSubmit('submitApplyFix')) {
            $banner = $this->processApplyFix();
        } elseif (Tools::isSubmit('submitApplyOptimize')) {
            $banner = $this->processApplyOptimize();
        } elseif (Tools::isSubmit('submitApplyTruncateCatalog')) {
            $banner = $this->processApplyTruncate('catalog');
        } elseif (Tools::isSubmit('submitApplyTruncateSales')) {
            $banner = $this->processApplyTruncate('sales');
        } elseif (Tools::isSubmit('submitPreviewCartOrphans')) {
            $banner = $this->renderPreviewCartOrphans();
        } elseif (Tools::isSubmit('submitApplyCartOrphans')) {
            $banner = $this->processApplyCartOrphans();
        } elseif (Tools::isSubmit('submitPreviewDeleteOrders')) {
            $banner = $this->renderPreviewDeleteOrders();
        } elseif (Tools::isSubmit('submitApplyDeleteOrders')) {
            $banner = $this->processApplyDeleteOrders();
        }

        return $this->renderStyle().'<div class="prestacleaner-wrap">'.$nudge.$banner.$this->renderTutorialPanel().$this->renderHealthPanel()
            .$this->renderSettingsForm().$this->renderBackupsPanel()
            .$this->renderActionPanel(
                'fix', $this->trans('Check & fix', [], 'Modules.Prestacleaner.Admin'),
                $this->trans('Scans core tables for rows that point at something already deleted (a product, an order, a language...) and removes only those orphan rows. Safe to run any time.', [], 'Modules.Prestacleaner.Admin'),
                'submitPreviewFix', 'submitApplyFix', 'backup_fix', self::CONF_BACKUP_BEFORE_FIX
            )
            .$this->renderActionPanel(
                'optimize', $this->trans('Clean & optimize', [], 'Modules.Prestacleaner.Admin'),
                $this->trans('Removes abandoned carts older than a month with no order, expired or exhausted cart rules, and re-numbers admin menu positions. Safe to run any time.', [], 'Modules.Prestacleaner.Admin'),
                'submitPreviewOptimize', 'submitApplyOptimize', 'backup_optimize', self::CONF_BACKUP_BEFORE_OPTIMIZE
            )
            .$this->renderCartOrphansPanel()
            .$this->renderTruncatePanel(
                'truncate_catalog', $this->trans('Reset the catalog', [], 'Modules.Prestacleaner.Admin'),
                $this->trans('Permanently deletes every product, category (except the root/home category), attribute, feature, manufacturer, supplier, and their images. There is no undo beyond the backup created below.', [], 'Modules.Prestacleaner.Admin'),
                'submitPreviewTruncateCatalog', 'submitApplyTruncateCatalog', 'confirm_phrase_catalog', self::CONFIRM_PHRASE_CATALOG
            )
            .$this->renderTruncatePanel(
                'truncate_sales', $this->trans('Reset orders & customers', [], 'Modules.Prestacleaner.Admin'),
                $this->trans('Permanently deletes every customer, cart, order, connection log and customer message. There is no undo beyond the backup created below. To remove only a few specific orders, use "Delete selected orders" below instead.', [], 'Modules.Prestacleaner.Admin'),
                'submitPreviewTruncateSales', 'submitApplyTruncateSales', 'confirm_phrase_sales', self::CONFIRM_PHRASE_SALES
            )
            .$this->renderDeleteOrdersPanel()
            .'</div>'
            .$this->renderMvuNotice() . MegVentureAdsWidgetV2::render('https://megventure.com/index.php?fc=module&module=virtualproductcombination&controller=adswidget');
    }

    protected function getConfigureUrl()
    {
        return $this->context->link->getAdminLink('AdminModules', false).'&configure='.$this->name.'&tab_module='.$this->tab.'&module_name='.$this->name;
    }

    protected function alert($type, $text)
    {
        return '<div class="alert alert-'.$type.'">'.$text.'</div>';
    }

    protected function processSettings()
    {
        $intervalRaw = Tools::getValue('auto_interval_days');
        $retentionRaw = Tools::getValue('backup_retention_days');

        if (!Validate::isInt($intervalRaw) || $intervalRaw < 1 || $intervalRaw > 365) {
            return $this->alert('danger', $this->trans('The scheduled-cleaning interval must be a whole number of days between 1 and 365. Nothing was saved.', [], 'Modules.Prestacleaner.Admin'));
        }
        if (!Validate::isInt($retentionRaw) || $retentionRaw < 0 || $retentionRaw > 365) {
            return $this->alert('danger', $this->trans('The backup retention must be a whole number of days between 0 and 365. Nothing was saved.', [], 'Modules.Prestacleaner.Admin'));
        }

        $reportEmail = trim((string) Tools::getValue('report_email', ''));
        if ($reportEmail !== '' && !PrestaCleanerMonthlyReport::isEmail($reportEmail)) {
            return $this->alert('danger', $this->trans('The address for the health report is not a valid e-mail address. Nothing was saved.', [], 'Modules.Prestacleaner.Admin'));
        }
        Configuration::updateGlobalValue(self::CONF_REPORT_ENABLED, (int) Tools::getValue('report_enabled', 0) ? 1 : 0);
        Configuration::updateGlobalValue(self::CONF_REPORT_EMAIL, $reportEmail);

        Configuration::updateGlobalValue(self::CONF_AUTO_ENABLED, (int) Tools::getValue('auto_enabled', 0) ? 1 : 0);
        Configuration::updateGlobalValue(self::CONF_AUTO_INTERVAL_DAYS, (int) $intervalRaw);
        Configuration::updateGlobalValue(self::CONF_BACKUP_RETENTION_DAYS, (int) $retentionRaw);
        Configuration::updateGlobalValue(self::CONF_BACKUP_BEFORE_FIX, (int) Tools::getValue('default_backup_fix', 0) ? 1 : 0);
        Configuration::updateGlobalValue(self::CONF_BACKUP_BEFORE_OPTIMIZE, (int) Tools::getValue('default_backup_optimize', 0) ? 1 : 0);
        Configuration::updateGlobalValue(self::CONF_BACKUP_BEFORE_TRUNCATE, (int) Tools::getValue('default_backup_truncate', 0) ? 1 : 0);
        Configuration::updateGlobalValue(self::CONF_BACKUP_BEFORE_DELETE_ORDERS, (int) Tools::getValue('default_backup_delete_orders', 0) ? 1 : 0);
        Configuration::updateGlobalValue(self::CONF_BACKUP_BEFORE_CART_ORPHANS, (int) Tools::getValue('default_backup_cart_orphans', 0) ? 1 : 0);
        Configuration::updateGlobalValue(self::CONF_AUTO_CART_ORPHANS, (int) Tools::getValue('auto_cart_orphans', 0) ? 1 : 0);

        $purged = self::purgeOldBackups((int) $retentionRaw);

        $message = $this->trans('Settings saved.', [], 'Modules.Prestacleaner.Admin');
        if ($purged > 0) {
            $message .= ' '.sprintf($this->trans('%d old backup file(s) past the retention period were also removed.', [], 'Modules.Prestacleaner.Admin'), $purged);
        }

        return $this->alert('success', $message);
    }

    protected function processTestReport()
    {
        $to = $this->getReportRecipient();
        if ($to !== '' && $this->sendHealthReport(true)) {
            return $this->alert('success', sprintf($this->trans('The test report was sent to %s.', [], 'Modules.Prestacleaner.Admin'), Tools::safeOutput($to)));
        }

        return $this->alert('danger', $this->trans('The test report could not be sent. Check the e-mail settings of the shop (Advanced Parameters > E-mail) and the address below.', [], 'Modules.Prestacleaner.Admin'));
    }

    protected function processRegenToken()
    {
        Configuration::updateGlobalValue(self::CONF_CRON_TOKEN, self::generateCronToken());

        return $this->alert('success', $this->trans('A new scheduled-cleaning URL was generated below. Update it wherever your old one was configured.', [], 'Modules.Prestacleaner.Admin'));
    }

    protected function processDeleteBackup()
    {
        $file = (string) Tools::getValue('backup_file');
        if (self::deleteBackup($file)) {
            return $this->alert('success', $this->trans('Backup file deleted.', [], 'Modules.Prestacleaner.Admin'));
        }

        return $this->alert('danger', $this->trans('That backup file could not be found or deleted.', [], 'Modules.Prestacleaner.Admin'));
    }

    protected function renderPreview($key)
    {
        switch ($key) {
            case 'fix':
                $rows = self::previewCheckAndFix();
                break;
            case 'optimize':
                $rows = self::previewCleanAndOptimize();
                break;
            case 'truncate_catalog':
                $rows = self::previewTruncate('catalog');
                break;
            default:
                $rows = self::previewTruncate('sales');
        }

        $this->previewResults[$key] = $rows;
        $total = array_sum(array_column($rows, 'count'));

        if ($total === 0) {
            return $this->alert('success', $this->trans('Preview complete: nothing would change.', [], 'Modules.Prestacleaner.Admin'));
        }

        return $this->alert('info', sprintf($this->trans('Preview complete: %d row(s) across %d table(s) would be affected. Nothing has been changed yet - see the details below.', [], 'Modules.Prestacleaner.Admin'), $total, count($rows)));
    }

    protected function processApplyFix()
    {
        $backup = (bool) Tools::getValue('backup_fix', 0);
        $result = self::runCheckAndFix($backup);

        return $this->renderApplyResult($result['logs'], $result['backup_file']);
    }

    protected function processApplyOptimize()
    {
        $backup = (bool) Tools::getValue('backup_optimize', 0);
        $result = self::runCleanAndOptimize($backup);

        return $this->renderApplyResult($result['logs'], $result['backup_file']);
    }

    protected function renderPreviewCartOrphans()
    {
        $found = self::findCartOrphans();
        $this->previewResults['cart_orphans'] = $found;
        $total = count($found['customizations']) + $found['phantom_count'];

        $message = sprintf(
            $this->trans('Preview complete: %d orphaned customization(s) and %d phantom cart line(s) with cart id 0 found. Nothing has been changed yet.', [], 'Modules.Prestacleaner.Admin'),
            count($found['customizations']), $found['phantom_count']
        );
        if ($found['skipped']) {
            $message .= ' '.sprintf($this->trans('%d customization(s) in a cart that already has an order will be left alone - see below.', [], 'Modules.Prestacleaner.Admin'), count($found['skipped']));
        }

        return $this->alert($total ? 'info' : 'success', $message);
    }

    protected function processApplyCartOrphans()
    {
        $backup = (bool) Tools::getValue('backup_cart_orphans', 0);
        $result = self::runCartOrphanCleanup($backup, 'manual');

        // Only the skipped list is worth showing after a run: everything else is gone.
        $this->previewResults['cart_orphans'] = ['customizations' => [], 'skipped' => $result['skipped'], 'phantom' => [], 'phantom_count' => 0, 'applied' => true];

        if ($result['error'] !== null) {
            return $this->alert('danger', $this->trans('The cleanup hit a database error and was rolled back - nothing was deleted. The error is in Advanced Parameters > Logs.', [], 'Modules.Prestacleaner.Admin'));
        }

        $message = sprintf(
            $this->trans('Done - %d orphaned customization(s) and %d phantom cart line(s) with cart id 0 removed.', [], 'Modules.Prestacleaner.Admin'),
            $result['removed_customizations'], $result['removed_phantom']
        );
        if ($result['backup_file']) {
            $message .= ' '.sprintf($this->trans('A backup was saved as %s (Advanced Parameters > DB Backup).', [], 'Modules.Prestacleaner.Admin'), '<code>'.Tools::safeOutput($result['backup_file']).'</code>');
        } elseif ($backup) {
            $message .= ' '.$this->trans('The backup could not be created - please check disk space and permissions.', [], 'Modules.Prestacleaner.Admin');
        }
        if ($result['skipped']) {
            $message .= ' '.sprintf($this->trans('%d customization(s) in carts that have an order were skipped - see below.', [], 'Modules.Prestacleaner.Admin'), count($result['skipped']));
        }

        return $this->alert($result['skipped'] ? 'warning' : 'success', $message);
    }

    protected function renderApplyResult(array $logs, $backupFile)
    {
        $total = array_sum(array_column($logs, 'count'));
        $message = $total === 0
            ? $this->trans('Done - nothing needed to be changed.', [], 'Modules.Prestacleaner.Admin')
            : sprintf($this->trans('Done - %d row(s) fixed across %d table(s).', [], 'Modules.Prestacleaner.Admin'), $total, count($logs));

        if ($backupFile) {
            $message .= ' '.sprintf($this->trans('A backup was saved as %s (Advanced Parameters > DB Backup).', [], 'Modules.Prestacleaner.Admin'), '<code>'.Tools::safeOutput($backupFile).'</code>');
        }

        return $this->alert('success', $message);
    }

    protected function processApplyTruncate($case)
    {
        $required = $case === 'catalog' ? self::CONFIRM_PHRASE_CATALOG : self::CONFIRM_PHRASE_SALES;
        $typed = strtoupper(trim((string) Tools::getValue('confirm_phrase_'.$case)));

        if ($typed !== $required) {
            return $this->alert('danger', sprintf($this->trans('You must type "%s" exactly to confirm. Nothing was deleted.', [], 'Modules.Prestacleaner.Admin'), $required));
        }

        $backup = (bool) Tools::getValue('backup_'.$case, 0);
        $backupFile = self::runTruncate($case, $backup);

        $message = $case === 'catalog'
            ? $this->trans('The catalog has been reset.', [], 'Modules.Prestacleaner.Admin')
            : $this->trans('Orders and customers have been reset.', [], 'Modules.Prestacleaner.Admin');

        if ($backupFile) {
            $message .= ' '.sprintf($this->trans('A full backup was saved as %s before deleting anything (Advanced Parameters > DB Backup).', [], 'Modules.Prestacleaner.Admin'), '<code>'.Tools::safeOutput($backupFile).'</code>');
        } elseif ($backup) {
            $message .= ' '.$this->trans('The backup could not be created - please check disk space and permissions.', [], 'Modules.Prestacleaner.Admin');
        }

        return $this->alert('warning', $message);
    }

    protected function renderStyle()
    {
        return '<style>
            .prestacleaner-wrap .panel{margin-bottom:20px}
            .prestacleaner-wrap .prestacleaner-score{display:flex;align-items:center;gap:20px;flex-wrap:wrap}
            .prestacleaner-wrap .prestacleaner-score-badge{font-size:32px;font-weight:700;border-radius:50%;width:88px;height:88px;display:flex;align-items:center;justify-content:center;color:#fff;flex:0 0 auto}
            .prestacleaner-wrap .prestacleaner-score-excellent{background:#4CAF50}
            .prestacleaner-wrap .prestacleaner-score-good{background:#8BC34A}
            .prestacleaner-wrap .prestacleaner-score-attention{background:#FF9800}
            .prestacleaner-wrap .prestacleaner-score-poor{background:#F44336}
            .prestacleaner-wrap .prestacleaner-reasons{list-style:none;margin:0;padding:0;flex:1 1 260px}
            .prestacleaner-wrap .prestacleaner-reasons li{padding:4px 0}
            .prestacleaner-wrap table.prestacleaner-table{width:100%;margin-top:10px}
            .prestacleaner-wrap .prestacleaner-cron-url{font-family:monospace;word-break:break-all;background:#f5f5f5;padding:6px 10px;border-radius:4px;display:inline-block}
            .prestacleaner-wrap .panel-danger .panel-heading{background:#f2dede;color:#a94442}
        </style>';
    }

    protected function renderTutorialPanel()
    {
        $steps = [
            $this->trans('The score below is computed live from your own database - it tells you if anything actually needs attention right now.', [], 'Modules.Prestacleaner.Admin'),
            $this->trans('The same score also appears in the left column of the PrestaShop Dashboard, clearly labelled as coming from this module, with a link straight back here.', [], 'Modules.Prestacleaner.Admin'),
            $this->trans('Every action has a "Preview" button: it reports exactly what would change without touching anything, so you can check before you commit.', [], 'Modules.Prestacleaner.Admin'),
            $this->trans('"Check & fix" and "Clean & optimize" are always safe to run and can be scheduled automatically below.', [], 'Modules.Prestacleaner.Admin'),
            $this->trans('Resetting the catalog or orders is permanent. Tick "back up first", then type the confirmation phrase exactly as shown to proceed.', [], 'Modules.Prestacleaner.Admin'),
            $this->trans('Need to remove just a handful of orders instead of everything? Search for them in "Delete selected orders" and pick only the ones you want.', [], 'Modules.Prestacleaner.Admin'),
            $this->trans('Backups made here appear under Advanced Parameters > DB Backup, where they can be downloaded or restored using the standard PrestaShop tool.', [], 'Modules.Prestacleaner.Admin'),
        ];

        $html = '<div class="panel">
            <div class="panel-heading"><i class="icon-info-circle"></i> '.$this->trans('How this module works', [], 'Modules.Prestacleaner.Admin').'</div>
            <div class="panel-body"><ol>';
        foreach ($steps as $step) {
            $html .= '<li>'.$step.'</li>';
        }

        return $html.'</ol></div></div>';
    }

    protected function renderHealthPanel()
    {
        $report = self::computeHealthReportCached(0);

        if (!empty($report['error'])) {
            return '<div class="panel">
                <div class="panel-heading"><i class="icon-dashboard"></i> '.$this->trans('Store health', [], 'Modules.Prestacleaner.Admin').'</div>
                <div class="panel-body">'.$this->alert('warning', $this->trans('The health check could not run this time - see Advanced Parameters > Logs for details. Every action below still works normally.', [], 'Modules.Prestacleaner.Admin')).'</div>
            </div>';
        }

        $badgeClass = 'prestacleaner-score-poor';
        if ($report['score'] >= 90) {
            $badgeClass = 'prestacleaner-score-excellent';
        } elseif ($report['score'] >= 70) {
            $badgeClass = 'prestacleaner-score-good';
        } elseif ($report['score'] >= 40) {
            $badgeClass = 'prestacleaner-score-attention';
        }

        $icons = ['success' => 'icon-check', 'info' => 'icon-info-circle', 'warning' => 'icon-warning'];
        $items = '';
        foreach ($report['reasons'] as $reason) {
            $iconClass = isset($icons[$reason['level']]) ? $icons[$reason['level']] : 'icon-info-circle';
            $items .= '<li><i class="'.$iconClass.'"></i> '.$reason['text'].'</li>';
        }

        return '<div class="panel">
            <div class="panel-heading"><i class="icon-dashboard"></i> '.$this->trans('Store health', [], 'Modules.Prestacleaner.Admin').'</div>
            <div class="panel-body prestacleaner-score">
                <div class="prestacleaner-score-badge '.$badgeClass.'">'.(int) $report['score'].'</div>
                <div>
                    <strong>'.Tools::safeOutput($report['label']).'</strong>
                    <ul class="prestacleaner-reasons">'.$items.'</ul>
                </div>
            </div>
        </div>';
    }

    protected function renderSettingsForm()
    {
        $action = $this->getConfigureUrl();
        $autoEnabled = Configuration::get(self::CONF_AUTO_ENABLED) ? ' checked="checked"' : '';
        $autoCartOrphans = Configuration::get(self::CONF_AUTO_CART_ORPHANS) ? ' checked="checked"' : '';
        $interval = (int) Configuration::get(self::CONF_AUTO_INTERVAL_DAYS);
        $retention = (int) Configuration::get(self::CONF_BACKUP_RETENTION_DAYS);
        $lastRun = (int) Configuration::get(self::CONF_AUTO_LAST_RUN);
        $lastRunText = $lastRun ? date('Y-m-d H:i', $lastRun) : $this->trans('never yet', [], 'Modules.Prestacleaner.Admin');
        $cronUrl = $this->getCronUrl();
        $reportEnabled = Configuration::get(self::CONF_REPORT_ENABLED) ? ' checked="checked"' : '';
        $reportEmail = Tools::safeOutput((string) Configuration::get(self::CONF_REPORT_EMAIL));
        $reportLast = (string) Configuration::get(self::CONF_REPORT_LAST_MONTH);
        $reportLastText = $reportLast !== '' ? Tools::safeOutput($reportLast) : $this->trans('never yet', [], 'Modules.Prestacleaner.Admin');

        $backupChecks = [
            'default_backup_fix' => self::CONF_BACKUP_BEFORE_FIX,
            'default_backup_optimize' => self::CONF_BACKUP_BEFORE_OPTIMIZE,
            'default_backup_truncate' => self::CONF_BACKUP_BEFORE_TRUNCATE,
            'default_backup_delete_orders' => self::CONF_BACKUP_BEFORE_DELETE_ORDERS,
            'default_backup_cart_orphans' => self::CONF_BACKUP_BEFORE_CART_ORPHANS,
        ];
        $backupLabels = [
            'default_backup_fix' => $this->trans('Back up by default before "Check & fix"', [], 'Modules.Prestacleaner.Admin'),
            'default_backup_optimize' => $this->trans('Back up by default before "Clean & optimize"', [], 'Modules.Prestacleaner.Admin'),
            'default_backup_truncate' => $this->trans('Back up by default before resetting the catalog or orders', [], 'Modules.Prestacleaner.Admin'),
            'default_backup_delete_orders' => $this->trans('Back up by default before deleting selected orders', [], 'Modules.Prestacleaner.Admin'),
            'default_backup_cart_orphans' => $this->trans('Back up by default before removing orphaned cart data', [], 'Modules.Prestacleaner.Admin'),
        ];
        $backupHtml = '';
        foreach ($backupChecks as $field => $confKey) {
            $checked = Configuration::get($confKey) ? ' checked="checked"' : '';
            $backupHtml .= '<div class="checkbox"><label><input type="checkbox" name="'.$field.'" value="1"'.$checked.'> '.$backupLabels[$field].'</label></div>';
        }

        return '<div class="panel">
            <div class="panel-heading"><i class="icon-calendar"></i> '.$this->trans('Scheduled maintenance & backups', [], 'Modules.Prestacleaner.Admin').'</div>
            <div class="panel-body">
                <form method="post" action="'.$action.'">
                    <div class="checkbox"><label><input type="checkbox" name="auto_enabled" value="1"'.$autoEnabled.'> '.$this->trans('Automatically run "Check & fix" and "Clean & optimize"', [], 'Modules.Prestacleaner.Admin').'</label></div>
                    <div class="checkbox" style="margin-left:20px"><label><input type="checkbox" name="auto_cart_orphans" value="1"'.$autoCartOrphans.'> '.$this->trans('Also remove "Orphaned cart data" on each scheduled run', [], 'Modules.Prestacleaner.Admin').'</label></div>
                    <div class="form-group">
                        <label>'.$this->trans('Every', [], 'Modules.Prestacleaner.Admin').'</label>
                        <input type="number" min="1" max="365" class="form-control" style="width:120px;display:inline-block" name="auto_interval_days" value="'.$interval.'"> '.$this->trans('day(s). Last run:', [], 'Modules.Prestacleaner.Admin').' '.$lastRunText.'
                    </div>
                    <div class="form-group">
                        <label>'.$this->trans('Keep backup files for', [], 'Modules.Prestacleaner.Admin').'</label>
                        <input type="number" min="0" max="365" class="form-control" style="width:120px;display:inline-block" name="backup_retention_days" value="'.$retention.'"> '.$this->trans('day(s) (0 = keep forever)', [], 'Modules.Prestacleaner.Admin').'
                    </div>
                    '.$backupHtml.'
                    <hr>
                    <div class="checkbox"><label><input type="checkbox" name="report_enabled" value="1"'.$reportEnabled.'> '.$this->trans('E-mail me the store health score once a month', [], 'Modules.Prestacleaner.Admin').'</label></div>
                    <div class="form-group">
                        <label>'.$this->trans('Send the health report to', [], 'Modules.Prestacleaner.Admin').'</label>
                        <input type="email" maxlength="255" class="form-control" style="width:320px;display:inline-block" name="report_email" value="'.$reportEmail.'" placeholder="'.Tools::safeOutput((string) Configuration::get('PS_SHOP_EMAIL')).'">
                        <p class="help-block">'.$this->trans('Empty = the e-mail address of the shop. The report holds the score, the change since the last report and what was found. It only reads the database and never deletes anything; it is sent even when scheduled cleaning is off. It leaves with the first cron call or back-office visit of a month. Last report:', [], 'Modules.Prestacleaner.Admin').' '.$reportLastText.'</p>
                    </div>
                    <p>'.$this->trans('For automation that works even without an admin ever logging in, add this address to a real server cron job (once a day is enough):', [], 'Modules.Prestacleaner.Admin').'</p>
                    <p class="prestacleaner-cron-url">'.Tools::safeOutput($cronUrl).'</p>
                    <button type="submit" name="submitPrestacleanerSettings" value="1" class="btn btn-primary">'.$this->trans('Save', [], 'Modules.Prestacleaner.Admin').'</button>
                </form>
                <form method="post" action="'.$action.'" style="margin-top:10px">
                    <button type="submit" name="submitPrestacleanerTestReport" value="1" class="btn btn-default">'.$this->trans('Send a test health report now', [], 'Modules.Prestacleaner.Admin').'</button>
                </form>
                <form method="post" action="'.$action.'" style="margin-top:10px">
                    <button type="submit" name="submitPrestacleanerRegenToken" value="1" class="btn btn-default" onclick="return confirm(\''.addslashes($this->trans('The old address will stop working immediately. Continue?', [], 'Modules.Prestacleaner.Admin')).'\');">'.$this->trans('Generate a new address', [], 'Modules.Prestacleaner.Admin').'</button>
                </form>
            </div>
        </div>';
    }

    protected function renderBackupsPanel()
    {
        $backups = self::listBackups();
        $action = $this->getConfigureUrl();

        if (!$backups) {
            $rows = '<tr><td colspan="4">'.$this->trans('No backup files yet.', [], 'Modules.Prestacleaner.Admin').'</td></tr>';
        } else {
            $rows = '';
            foreach ($backups as $backup) {
                $rows .= '<tr>
                    <td>'.Tools::safeOutput($backup['label']).'</td>
                    <td>'.date('Y-m-d H:i', $backup['date']).'</td>
                    <td>'.self::formatBytes($backup['size']).'</td>
                    <td><form method="post" action="'.$action.'" onclick="return confirm(\''.addslashes($this->trans('Delete this backup file?', [], 'Modules.Prestacleaner.Admin')).'\');">
                        <input type="hidden" name="backup_file" value="'.Tools::safeOutput($backup['file']).'">
                        <button type="submit" name="submitPrestacleanerDeleteBackup" value="1" class="btn btn-default btn-xs"><i class="icon-trash"></i></button>
                    </form></td>
                </tr>';
            }
        }

        return '<div class="panel">
            <div class="panel-heading"><i class="icon-archive"></i> '.$this->trans('Backup files', [], 'Modules.Prestacleaner.Admin').'</div>
            <div class="panel-body">
                <p>'.$this->trans('Database-only snapshots this module created before its own cleanup actions. Download or restore them from Advanced Parameters > DB Backup.', [], 'Modules.Prestacleaner.Admin').'</p>
                <table class="table prestacleaner-table">
                    <thead><tr>
                        <th>'.$this->trans('Action', [], 'Modules.Prestacleaner.Admin').'</th>
                        <th>'.$this->trans('Created', [], 'Modules.Prestacleaner.Admin').'</th>
                        <th>'.$this->trans('Size', [], 'Modules.Prestacleaner.Admin').'</th>
                        <th></th>
                    </tr></thead>
                    <tbody>'.$rows.'</tbody>
                </table>
            </div>
        </div>';
    }

    protected function renderPreviewTable($key)
    {
        if (!isset($this->previewResults[$key])) {
            return '';
        }

        $rows = $this->previewResults[$key];
        if (!$rows) {
            return '';
        }

        $hasDescription = isset($rows[0]['description']);
        $html = '<table class="table prestacleaner-table"><thead><tr><th>'.$this->trans('Table', [], 'Modules.Prestacleaner.Admin').'</th>';
        $html .= $hasDescription ? '<th>'.$this->trans('Reason', [], 'Modules.Prestacleaner.Admin').'</th>' : '';
        $html .= '<th>'.$this->trans('Row(s) affected', [], 'Modules.Prestacleaner.Admin').'</th></tr></thead><tbody>';

        foreach ($rows as $row) {
            $html .= '<tr><td><code>'.Tools::safeOutput($row['table']).'</code></td>';
            $html .= $hasDescription ? '<td>'.Tools::safeOutput($row['description']).'</td>' : '';
            $html .= '<td>'.(int) $row['count'].'</td></tr>';
        }

        return $html.'</tbody></table>';
    }

    protected function renderActionPanel($key, $title, $description, $previewSubmit, $applySubmit, $backupField, $backupConfKey)
    {
        $action = $this->getConfigureUrl();
        $checked = Configuration::get($backupConfKey) ? ' checked="checked"' : '';

        return '<div class="panel">
            <div class="panel-heading"><i class="icon-cogs"></i> '.$title.'</div>
            <div class="panel-body">
                <p>'.$description.'</p>
                <form method="post" action="'.$action.'">
                    <div class="checkbox"><label><input type="checkbox" name="'.$backupField.'" value="1"'.$checked.'> '.$this->trans('Back up the affected rows first', [], 'Modules.Prestacleaner.Admin').'</label></div>
                    <button type="submit" name="'.$previewSubmit.'" value="1" class="btn btn-default">'.$this->trans('Preview (no changes)', [], 'Modules.Prestacleaner.Admin').'</button>
                    <button type="submit" name="'.$applySubmit.'" value="1" class="btn btn-primary">'.$this->trans('Apply', [], 'Modules.Prestacleaner.Admin').'</button>
                </form>
                '.$this->renderPreviewTable($key).'
            </div>
        </div>';
    }

    protected function renderCartOrphansPanel()
    {
        $action = $this->getConfigureUrl();
        $checked = Configuration::get(self::CONF_BACKUP_BEFORE_CART_ORPHANS) ? ' checked="checked"' : '';

        return '<div class="panel">
            <div class="panel-heading"><i class="icon-shopping-cart"></i> '.$this->trans('Orphaned cart data', [], 'Modules.Prestacleaner.Admin').'</div>
            <div class="panel-body">
                <p>'.$this->trans('Finds cart rows that still add to cart quantities although no valid cart line stands behind them: customizations still sitting in a cart after customization was switched off on their product, and cart lines saved under cart id 0, which no real cart can have. A cart that already became an order is never touched - it is listed below for you to review instead.', [], 'Modules.Prestacleaner.Admin').'</p>
                <form method="post" action="'.$action.'">
                    <div class="checkbox"><label><input type="checkbox" name="backup_cart_orphans" value="1"'.$checked.'> '.$this->trans('Back up the affected rows first', [], 'Modules.Prestacleaner.Admin').'</label></div>
                    <button type="submit" name="submitPreviewCartOrphans" value="1" class="btn btn-default">'.$this->trans('Preview (no changes)', [], 'Modules.Prestacleaner.Admin').'</button>
                    <button type="submit" name="submitApplyCartOrphans" value="1" class="btn btn-primary" onclick="return confirm(\''.addslashes($this->trans('Remove the orphaned cart data found by the preview?', [], 'Modules.Prestacleaner.Admin')).'\');">'.$this->trans('Apply', [], 'Modules.Prestacleaner.Admin').'</button>
                </form>
                '.$this->renderCartOrphansPreview().'
            </div>
        </div>';
    }

    protected function renderCartOrphansPreview()
    {
        if (!isset($this->previewResults['cart_orphans'])) {
            return '';
        }

        $found = $this->previewResults['cart_orphans'];
        $limit = self::CART_ORPHANS_PREVIEW_LIMIT;
        $html = '';

        if (empty($found['applied'])) {
            $rows = [];
            foreach (array_slice($found['customizations'], 0, $limit) as $row) {
                $rows[] = [(int) $row['id_cart'], (int) $row['id_product'], (int) $row['id_customization'], (string) $row['date_add']];
            }
            $html .= $this->renderCartOrphansTable(
                sprintf($this->trans('Customizations whose product has no customization field left: %d', [], 'Modules.Prestacleaner.Admin'), count($found['customizations'])),
                [$this->trans('Cart', [], 'Modules.Prestacleaner.Admin'), $this->trans('Product', [], 'Modules.Prestacleaner.Admin'), $this->trans('Customization', [], 'Modules.Prestacleaner.Admin'), $this->trans('Added', [], 'Modules.Prestacleaner.Admin')],
                $rows, count($found['customizations'])
            );

            $rows = [];
            foreach ($found['phantom'] as $row) {
                $rows[] = [(int) $row['id_cart'], (int) $row['id_product'], (int) $row['id_customization'], (string) $row['date_add']];
            }
            $html .= $this->renderCartOrphansTable(
                sprintf($this->trans('Cart lines saved under cart id 0: %d', [], 'Modules.Prestacleaner.Admin'), $found['phantom_count']),
                [$this->trans('Cart', [], 'Modules.Prestacleaner.Admin'), $this->trans('Product', [], 'Modules.Prestacleaner.Admin'), $this->trans('Customization', [], 'Modules.Prestacleaner.Admin'), $this->trans('Added', [], 'Modules.Prestacleaner.Admin')],
                $rows, $found['phantom_count']
            );
        }

        if ($found['skipped']) {
            $items = '';
            foreach (array_slice($found['skipped'], 0, $limit) as $row) {
                $items .= '<li>'.sprintf(
                    $this->trans('Skipped: cart #%d has a linked order (%s), review manually - product %d, customization %d.', [], 'Modules.Prestacleaner.Admin'),
                    (int) $row['id_cart'], '#'.implode(', #', array_map('intval', $row['id_orders'])), (int) $row['id_product'], (int) $row['id_customization']
                ).'</li>';
            }
            $html .= $this->alert('warning', '<ul style="margin:0">'.$items.'</ul>');
        }

        return $html;
    }

    protected function renderCartOrphansTable($heading, array $headers, array $rows, $total)
    {
        $html = '<h4 style="margin-top:15px">'.Tools::safeOutput($heading).'</h4>';
        if (!$rows) {
            return $html.'<p>'.$this->trans('None found.', [], 'Modules.Prestacleaner.Admin').'</p>';
        }

        $html .= '<table class="table prestacleaner-table"><thead><tr>';
        foreach ($headers as $header) {
            $html .= '<th>'.$header.'</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $cells) {
            $html .= '<tr><td>#'.(int) $cells[0].'</td><td>'.(int) $cells[1].'</td><td>'.(int) $cells[2].'</td><td>'.Tools::safeOutput($cells[3]).'</td></tr>';
        }
        $html .= '</tbody></table>';

        if ($total > count($rows)) {
            $html .= '<p>'.sprintf($this->trans('Showing the first %d of %d.', [], 'Modules.Prestacleaner.Admin'), count($rows), $total).'</p>';
        }

        return $html;
    }

    protected function renderTruncatePanel($key, $title, $description, $previewSubmit, $applySubmit, $confirmField, $requiredPhrase)
    {
        $action = $this->getConfigureUrl();
        $case = str_replace('confirm_phrase_', '', $confirmField);
        $backupField = 'backup_'.$case;
        $checked = Configuration::get(self::CONF_BACKUP_BEFORE_TRUNCATE) ? ' checked="checked"' : '';

        return '<div class="panel panel-danger">
            <div class="panel-heading"><i class="icon-warning"></i> '.$title.'</div>
            <div class="panel-body">
                <p>'.$description.'</p>
                <form method="post" action="'.$action.'">
                    <div class="checkbox"><label><input type="checkbox" name="'.$backupField.'" value="1"'.$checked.'> '.$this->trans('Back up everything first (recommended)', [], 'Modules.Prestacleaner.Admin').'</label></div>
                    <div class="form-group">
                        <label>'.sprintf($this->trans('Type %s to confirm:', [], 'Modules.Prestacleaner.Admin'), '<code>'.$requiredPhrase.'</code>').'</label>
                        <input type="text" class="form-control" style="max-width:260px" name="'.$confirmField.'" autocomplete="off" placeholder="'.$requiredPhrase.'">
                    </div>
                    <button type="submit" name="'.$previewSubmit.'" value="1" class="btn btn-default">'.$this->trans('Preview (no changes)', [], 'Modules.Prestacleaner.Admin').'</button>
                    <button type="submit" name="'.$applySubmit.'" value="1" class="btn btn-danger" onclick="return confirm(\''.addslashes($this->trans('This cannot be undone except from a backup. Continue?', [], 'Modules.Prestacleaner.Admin')).'\');">'.$this->trans('Delete permanently', [], 'Modules.Prestacleaner.Admin').'</button>
                </form>
                '.$this->renderPreviewTable($key).'
            </div>
        </div>';
    }

    /**
     * Tools::displayPrice() was removed in PrestaShop 9 (deprecated since
     * 1.7.6), so it can fatal there with "Call to undefined method" -
     * prefer the locale formatter and fall back only where it's absent.
     */
    protected function formatOrderPrice($amount, $idCurrency)
    {
        $isoCode = $this->context->currency->iso_code;
        if ($idCurrency) {
            try {
                $currency = new Currency((int) $idCurrency);
                if (Validate::isLoadedObject($currency)) {
                    $isoCode = $currency->iso_code;
                }
            } catch (Throwable $e) {
                // Keep the context currency's ISO code.
            }
        }

        if (method_exists($this->context, 'getCurrentLocale')) {
            return $this->context->getCurrentLocale()->formatPrice((float) $amount, $isoCode);
        }
        if (method_exists('Tools', 'displayPrice')) {
            return Tools::displayPrice($amount);
        }

        return Tools::safeOutput(number_format((float) $amount, 2).' '.$isoCode);
    }

    protected function renderDeleteOrdersPanel()
    {
        $filters = [
            'search' => trim((string) Tools::getValue('order_search', '')),
            'status' => (int) Tools::getValue('order_status', 0),
            'date_from' => (string) Tools::getValue('order_date_from', ''),
            'date_to' => (string) Tools::getValue('order_date_to', ''),
        ];
        $page = max(1, (int) Tools::getValue('order_page', 1));
        $action = $this->getConfigureUrl();

        $html = '<div class="panel panel-danger">
            <div class="panel-heading"><i class="icon-trash"></i> '.$this->trans('Delete selected orders', [], 'Modules.Prestacleaner.Admin').'</div>
            <div class="panel-body">
                <p>'.$this->trans('Search for specific orders - stray test transactions, for example - and permanently delete only the ones you pick. Everything else is left untouched.', [], 'Modules.Prestacleaner.Admin').'</p>
                <form method="get" action="'.$action.'" class="form-inline" style="margin-bottom:15px">
                    <input type="hidden" name="configure" value="'.Tools::safeOutput($this->name).'">
                    <input type="hidden" name="tab_module" value="'.Tools::safeOutput($this->tab).'">
                    <input type="hidden" name="module_name" value="'.Tools::safeOutput($this->name).'">
                    <input type="text" class="form-control" name="order_search" value="'.Tools::safeOutput($filters['search']).'" placeholder="'.$this->trans('Order ID or reference', [], 'Modules.Prestacleaner.Admin').'">
                    <select class="form-control" name="order_status">
                        <option value="0">'.$this->trans('Any status', [], 'Modules.Prestacleaner.Admin').'</option>';

        foreach (OrderState::getOrderStates((int) $this->context->language->id) as $state) {
            $selected = ((int) $state['id_order_state'] === $filters['status']) ? ' selected="selected"' : '';
            $html .= '<option value="'.(int) $state['id_order_state'].'"'.$selected.'>'.Tools::safeOutput($state['name']).'</option>';
        }

        $html .= '</select>
                    <input type="date" class="form-control" name="order_date_from" value="'.Tools::safeOutput($filters['date_from']).'">
                    <input type="date" class="form-control" name="order_date_to" value="'.Tools::safeOutput($filters['date_to']).'">
                    <button type="submit" class="btn btn-default">'.$this->trans('Search', [], 'Modules.Prestacleaner.Admin').'</button>
                </form>';

        $result = self::queryFilteredOrders($filters, $page);

        if (!$result['rows']) {
            return $html.$this->alert('info', $this->trans('No orders match this search.', [], 'Modules.Prestacleaner.Admin')).'</div></div>';
        }

        $backupChecked = Configuration::get(self::CONF_BACKUP_BEFORE_DELETE_ORDERS) ? ' checked="checked"' : '';

        $html .= '<form method="post" action="'.$action.'">
            <input type="hidden" name="order_search" value="'.Tools::safeOutput($filters['search']).'">
            <input type="hidden" name="order_status" value="'.(int) $filters['status'].'">
            <input type="hidden" name="order_date_from" value="'.Tools::safeOutput($filters['date_from']).'">
            <input type="hidden" name="order_date_to" value="'.Tools::safeOutput($filters['date_to']).'">
            <input type="hidden" name="order_page" value="'.(int) $result['page'].'">
            <table class="table prestacleaner-table">
                <thead><tr>
                    <th><input type="checkbox" onclick="var b=this.form.querySelectorAll(\'.pc-order-cb\');for(var i=0;i<b.length;i++){b[i].checked=this.checked;}"></th>
                    <th>'.$this->trans('ID', [], 'Modules.Prestacleaner.Admin').'</th>
                    <th>'.$this->trans('Reference', [], 'Modules.Prestacleaner.Admin').'</th>
                    <th>'.$this->trans('Date', [], 'Modules.Prestacleaner.Admin').'</th>
                    <th>'.$this->trans('Customer', [], 'Modules.Prestacleaner.Admin').'</th>
                    <th>'.$this->trans('Status', [], 'Modules.Prestacleaner.Admin').'</th>
                    <th>'.$this->trans('Total', [], 'Modules.Prestacleaner.Admin').'</th>
                </tr></thead>
                <tbody>';

        foreach ($result['rows'] as $row) {
            $html .= '<tr>
                <td><input type="checkbox" class="pc-order-cb" name="order_ids[]" value="'.(int) $row['id_order'].'"></td>
                <td>#'.(int) $row['id_order'].'</td>
                <td>'.Tools::safeOutput($row['reference']).'</td>
                <td>'.Tools::safeOutput($row['date_add']).'</td>
                <td>'.Tools::safeOutput(trim((string) $row['customer_name'])).'<br><small>'.Tools::safeOutput((string) $row['email']).'</small></td>
                <td>'.Tools::safeOutput((string) $row['status']).'</td>
                <td>'.$this->formatOrderPrice($row['total_paid'], $row['id_currency']).'</td>
            </tr>';
        }

        $html .= '</tbody></table>'.$this->renderOrderPagination($result, $filters);

        $html .= '<div class="checkbox"><label><input type="checkbox" name="backup_delete_orders" value="1"'.$backupChecked.'> '.$this->trans('Back up the selected orders first', [], 'Modules.Prestacleaner.Admin').'</label></div>
            <div class="checkbox"><label><input type="checkbox" name="confirm_delete_orders" value="1"> '.$this->trans('I understand the checked orders will be permanently deleted', [], 'Modules.Prestacleaner.Admin').'</label></div>
            <button type="submit" name="submitPreviewDeleteOrders" value="1" class="btn btn-default">'.$this->trans('Preview selected (no changes)', [], 'Modules.Prestacleaner.Admin').'</button>
            <button type="submit" name="submitApplyDeleteOrders" value="1" class="btn btn-danger" onclick="return confirm(\''.addslashes($this->trans('Delete the checked orders permanently?', [], 'Modules.Prestacleaner.Admin')).'\');">'.$this->trans('Delete selected', [], 'Modules.Prestacleaner.Admin').'</button>
        </form>';

        $html .= $this->renderPreviewTable('delete_orders');

        return $html.'</div></div>';
    }

    protected function renderOrderPagination(array $result, array $filters)
    {
        if ($result['pages'] <= 1) {
            return '';
        }

        $base = $this->getConfigureUrl()
            .'&order_search='.urlencode($filters['search'])
            .'&order_status='.(int) $filters['status']
            .'&order_date_from='.urlencode($filters['date_from'])
            .'&order_date_to='.urlencode($filters['date_to']);

        $html = '<p>';
        if ($result['page'] > 1) {
            $html .= '<a class="btn btn-default btn-xs" href="'.$base.'&order_page='.($result['page'] - 1).'">'.$this->trans('Previous', [], 'Modules.Prestacleaner.Admin').'</a> ';
        }
        $html .= sprintf($this->trans('Page %d of %d', [], 'Modules.Prestacleaner.Admin'), $result['page'], $result['pages']);
        if ($result['page'] < $result['pages']) {
            $html .= ' <a class="btn btn-default btn-xs" href="'.$base.'&order_page='.($result['page'] + 1).'">'.$this->trans('Next', [], 'Modules.Prestacleaner.Admin').'</a>';
        }

        return $html.'</p>';
    }

    protected function renderPreviewDeleteOrders()
    {
        $orderIds = (array) Tools::getValue('order_ids', []);
        $sanitized = self::sanitizeOrderIds($orderIds);

        if (!$sanitized) {
            return $this->alert('danger', $this->trans('Select at least one order first.', [], 'Modules.Prestacleaner.Admin'));
        }

        $rows = self::previewDeleteOrders($orderIds);
        $this->previewResults['delete_orders'] = $rows;
        $total = array_sum(array_column($rows, 'count'));

        return $this->alert('info', sprintf(
            $this->trans('Preview complete: deleting %d order(s) would remove %d row(s) across %d table(s). Nothing has been changed yet.', [], 'Modules.Prestacleaner.Admin'),
            count($sanitized), $total, count($rows)
        ));
    }

    protected function processApplyDeleteOrders()
    {
        $orderIds = self::sanitizeOrderIds(Tools::getValue('order_ids', []));

        if (!$orderIds) {
            return $this->alert('danger', $this->trans('Select at least one order first. Nothing was deleted.', [], 'Modules.Prestacleaner.Admin'));
        }
        if (!Tools::getValue('confirm_delete_orders')) {
            return $this->alert('danger', $this->trans('Tick "I understand..." to confirm. Nothing was deleted.', [], 'Modules.Prestacleaner.Admin'));
        }

        $backup = (bool) Tools::getValue('backup_delete_orders', 0);
        $result = self::runDeleteOrders($orderIds, $backup);

        $message = sprintf($this->trans('%d order(s) permanently deleted.', [], 'Modules.Prestacleaner.Admin'), $result['deleted']);
        if ($result['backup_file']) {
            $message .= ' '.sprintf($this->trans('A backup was saved as %s (Advanced Parameters > DB Backup).', [], 'Modules.Prestacleaner.Admin'), '<code>'.Tools::safeOutput($result['backup_file']).'</code>');
        } elseif ($backup) {
            $message .= ' '.$this->trans('The backup could not be created - please check disk space and permissions.', [], 'Modules.Prestacleaner.Admin');
        }

        return $this->alert('warning', $message);
    }
}
