<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Protokolldateien der Shop-Software (logs/*.log) nach FCS_LOG_FILES_RETENTION_DAYS Tagen bereinigen
 * (Datenschutzerklärung 3.1.4: "Die Protokolle der Shop-Software werden nach 30 Tagen gelöscht").
 *
 * - Laufende Dateien (z. B. error.log): Einträge vor der Frist werden entfernt. Ein Eintrag beginnt mit
 *   "JJJJ-MM-TT HH:MM:SS"; Folgezeilen (Stacktraces) gehören zum vorherigen Eintrag.
 *   Die Datei wird an Ort und Stelle mit Sperre neu geschrieben (Besitzer und Rechte bleiben).
 * - Von CakePHP rotierte Dateien (error.log.1, error.log.1700000000 …) werden gelöscht, wenn sie
 *   seit der Frist nicht mehr geändert wurden.
 * 0 = aus. Nicht betroffen: Protokolle des Webservers (Serverkonfiguration).
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

namespace App\Services\DataRetention;

use App\Services\MailTransportService;
use Cake\I18n\DateTime;
use Cake\Log\Log;

class LogFileRetentionService
{

    public const DEFAULT_RETENTION_DAYS = 30;
    public const MAX_RETENTION_DAYS = 3650;

    private const ENTRY_START = '/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/';

    protected string $logDir;

    public function __construct(?string $logDir = null)
    {
        $this->logDir = rtrim($logDir ?? LOGS, DS);
    }

    public static function getRetentionDays(): int
    {
        $value = MailTransportService::readSetting('FCS_LOG_FILES_RETENTION_DAYS');
        if ($value === null || $value === '' || !is_numeric($value)) {
            return self::DEFAULT_RETENTION_DAYS;
        }
        return min(self::MAX_RETENTION_DAYS, max(0, (int)$value));
    }

    /**
     * @return array{files: int, entries: int}
     */
    public function purge(?int $retentionDays = null, bool $dryRun = false): array
    {
        $result = ['files' => 0, 'entries' => 0];
        $retentionDays ??= self::getRetentionDays();
        if ($retentionDays <= 0 || !is_dir($this->logDir)) {
            return $result;
        }
        $cutoff = DateTime::now()->subDays($retentionDays);
        $cutoffString = $cutoff->format('Y-m-d H:i:s');

        foreach (new \DirectoryIterator($this->logDir) as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $name = $file->getFilename();
            $path = $file->getPathname();
            if (preg_match('/\.log\.[0-9]+$/', $name)) {
                if ($file->getMTime() < $cutoff->getTimestamp()) {
                    if (!$dryRun && !@unlink($path)) {
                        Log::warning('Log retention: could not delete ' . $name);
                        continue;
                    }
                    $result['files']++;
                }
                continue;
            }
            if (str_ends_with($name, '.log')) {
                $result['entries'] += $this->trimFile($path, $cutoffString, $dryRun);
            }
        }
        return $result;
    }

    /**
     * Entfernt Einträge vor $cutoffString am Anfang der Datei. Gibt die Zahl der entfernten Einträge zurück.
     */
    protected function trimFile(string $path, string $cutoffString, bool $dryRun): int
    {
        $handle = @fopen($path, $dryRun ? 'r' : 'r+');
        if ($handle === false) {
            Log::warning('Log retention: could not open ' . basename($path));
            return 0;
        }
        try {
            if (!flock($handle, $dryRun ? LOCK_SH : LOCK_EX)) {
                return 0;
            }
            $removed = 0;
            $keepFrom = null;
            $offset = 0;
            while (($line = fgets($handle)) !== false) {
                if (preg_match(self::ENTRY_START, $line, $matches)) {
                    if ($matches[1] >= $cutoffString) {
                        $keepFrom = $offset;
                        break;
                    }
                    $removed++;
                }
                $offset += strlen($line);
            }
            if ($removed === 0) {
                return 0;
            }
            if ($dryRun) {
                return $removed;
            }
            $rest = '';
            if ($keepFrom !== null) {
                fseek($handle, $keepFrom);
                $rest = (string)stream_get_contents($handle);
            }
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, $rest);
            fflush($handle);
            return $removed;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

}
