<?php
/**
 * @author    MEG Venture <info@megventure.com>
 * @copyright 2019-2026 MEG Venture & Consulting Ltd.
 * @license   https://opensource.org/licenses/MIT MIT License
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Monthly store-health e-mail: the rules that need no shop to be checked.
 *
 * The report only reads. It never deletes, repairs or optimizes anything - that stays with the
 * scheduled maintenance, which has its own switch.
 */
class PrestaCleanerMonthlyReport
{
    /**
     * Whether a report is due: switched on, and none was sent in the month of $now.
     *
     * @param mixed $enabled
     * @param mixed $lastMonth "Y-m" of the last report, or empty
     * @param int $now Unix time
     *
     * @return bool
     */
    public static function isDue($enabled, $lastMonth, $now)
    {
        return (bool) $enabled && date('Y-m', (int) $now) !== (string) $lastMonth;
    }

    /**
     * Address the report goes to: the configured one when it is an address, otherwise the shop's.
     *
     * @param mixed $configured
     * @param mixed $shopEmail
     *
     * @return string '' when neither is an e-mail address
     */
    public static function recipient($configured, $shopEmail)
    {
        foreach ([$configured, $shopEmail] as $candidate) {
            $candidate = is_string($candidate) ? trim($candidate) : '';
            if ($candidate !== '' && self::isEmail($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * One address only: a list or a header injection is not an address.
     *
     * @param string $value
     *
     * @return bool
     */
    public static function isEmail($value)
    {
        return is_string($value) && strlen($value) <= 255 && !preg_match('/[\s,;<>"]/', $value)
            && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Change of the score since the last report.
     *
     * @param mixed $score
     * @param mixed $previous score of the last report; '' or false when there was none
     *
     * @return int|null null when there is nothing to compare with
     */
    public static function change($score, $previous)
    {
        if ($score === null || $previous === null || $previous === false || $previous === '' || !is_numeric($previous)) {
            return null;
        }

        return (int) $score - (int) $previous;
    }

    /**
     * Findings of a health report as an HTML list and as plain text.
     *
     * @param array $report result of PrestaCleaner::computeHealthReport()
     *
     * @return array html and txt
     */
    public static function findings(array $report)
    {
        $html = '';
        $txt = '';
        $reasons = isset($report['reasons']) && is_array($report['reasons']) ? $report['reasons'] : [];
        foreach ($reasons as $reason) {
            $text = isset($reason['text']) ? trim((string) $reason['text']) : '';
            if ($text === '') {
                continue;
            }
            $html .= '<li>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</li>';
            $txt .= '- ' . $text . "\n";
        }

        return ['html' => $html !== '' ? '<ul>' . $html . '</ul>' : '', 'txt' => rtrim($txt)];
    }

    /**
     * Whether a health report can be mailed: it has a score and did not fail.
     *
     * @param mixed $report
     *
     * @return bool
     */
    public static function isUsable($report)
    {
        return is_array($report) && empty($report['error']) && isset($report['score']) && is_numeric($report['score']);
    }
}
