<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Datenbank-Sicherungen des FCS-Cronjobs "BackupDatabase" nach FCS_DB_BACKUP_RETENTION_DAYS Tagen löschen.
 *
 * - Betroffen sind nur Dateien, die BackupDatabaseCommand anlegt: files_private/db-backups/{host}-JJJJ-MM-TT_HH-MM-SS.bz2.
 *   Andere Dateien im Ordner (z. B. händisch abgelegte Sicherungen) bleiben unberührt.
 * - Maßgeblich ist der Zeitpunkt im Dateinamen (Zeitpunkt der Sicherung), nicht das Änderungsdatum der Datei.
 * - Die jüngste Sicherung wird nie gelöscht, auch wenn sie älter als die Frist ist (z. B. wenn die Sicherung
 *   länger nicht lief).
 * - 0 = aus. Der Original-FoodCoopShop räumt den Ordner nicht auf.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

namespace App\Services\DataRetention;

use App\Services\MailTransportService;
use Cake\I18n\DateTime;
use Cake\Log\Log;

class DbBackupRetentionService
{

    public const DEFAULT_RETENTION_DAYS = 14;
    public const MAX_RETENTION_DAYS = 3650;

    // Dateiname wie in BackupDatabaseCommand: {host}-date('Y-m-d_H-i-s').bz2
    private const FILE_PATTERN = '/-(\d{4}-\d{2}-\d{2})_(\d{2})-(\d{2})-(\d{2})\.bz2$/';

    protected string $backupDir;

    public function __construct(?string $backupDir = null)
    {
        $this->backupDir = rtrim($backupDir ?? self::getDefaultBackupDir(), DS);
    }

    public static function getDefaultBackupDir(): string
    {
        return ROOT . DS . 'files_private' . DS . 'db-backups';
    }

    public static function getRetentionDays(): int
    {
        $value = MailTransportService::readSetting('FCS_DB_BACKUP_RETENTION_DAYS');
        if ($value === null || $value === '' || !is_numeric($value)) {
            return self::DEFAULT_RETENTION_DAYS;
        }
        return min(self::MAX_RETENTION_DAYS, max(0, (int)$value));
    }

    /**
     * Löscht Sicherungen, die älter als die Frist sind, außer der jüngsten. Mit $dryRun wird nur gezählt.
     *
     * @return array{files: int, bytes: int, total: int}
     */
    public function purge(?int $retentionDays = null, bool $dryRun = false, ?DateTime $now = null): array
    {
        $result = ['files' => 0, 'bytes' => 0, 'total' => 0];
        $retentionDays ??= self::getRetentionDays();
        if (!is_dir($this->backupDir)) {
            return $result;
        }

        // Sicherung => Zeitpunkt laut Dateiname
        $backups = [];
        foreach (new \DirectoryIterator($this->backupDir) as $file) {
            if (!$file->isFile() || $file->isLink()) {
                continue;
            }
            if (!preg_match(self::FILE_PATTERN, $file->getFilename(), $matches)) {
                continue;
            }
            $timestamp = strtotime($matches[1] . ' ' . $matches[2] . ':' . $matches[3] . ':' . $matches[4]);
            if ($timestamp === false) {
                continue;
            }
            $backups[$file->getPathname()] = $timestamp;
        }
        $result['total'] = count($backups);
        if ($retentionDays <= 0 || count($backups) < 2) {
            return $result;
        }

        // jüngste Sicherung behalten (bei gleichem Zeitpunkt die mit dem größten Namen)
        uksort($backups, fn(string $a, string $b): int => $backups[$a] <=> $backups[$b] ?: strcmp($a, $b));
        array_pop($backups);

        $cutoff = ($now ?? DateTime::now())->subDays($retentionDays)->getTimestamp();
        foreach ($backups as $path => $timestamp) {
            if ($timestamp >= $cutoff) {
                continue;
            }
            $size = (int)@filesize($path);
            if (!$dryRun && !@unlink($path)) {
                Log::warning('DB backup retention: could not delete ' . basename($path));
                continue;
            }
            $result['files']++;
            $result['bytes'] += $size;
        }
        return $result;
    }

}
