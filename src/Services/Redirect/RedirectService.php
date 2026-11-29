<?php
declare(strict_types=1);

namespace App\Services\Redirect;

use Cake\Cache\Cache;
use Cake\Database\Exception\DatabaseException;
use Cake\ORM\TableRegistry;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Weiterleitungen alter URLs: CSV-Parsing, Validierung, Import und Nachschlagen (gecacht).
 *
 * CSV-Format (UTF-8, Trennzeichen ";", Kopfzeile optional):
 *   alt;neu;status
 *   /old-page/;/new-page/;301
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class RedirectService
{

    public const STATUS_MOVED_PERMANENTLY = 301;
    public const STATUS_FOUND = 302;
    public const DEFAULT_STATUS = self::STATUS_MOVED_PERMANENTLY;
    public const ALLOWED_STATUS_CODES = [self::STATUS_MOVED_PERMANENTLY, self::STATUS_FOUND];

    public const CACHE_CONFIG = '_cake_model_';
    public const CACHE_KEY = 'redirects_map';

    private const MAX_LENGTH = 255;

    /**
     * Pfad normalisieren: Leerzeichen entfernen, abschließenden Slash entfernen (außer bei "/").
     */
    public static function normalizePath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }
        $trimmed = rtrim($path, '/');
        return $trimmed === '' ? '/' : $trimmed;
    }

    public static function isValidSource(string $path): bool
    {
        return strlen($path) <= self::MAX_LENGTH
            && str_starts_with($path, '/')
            && !str_starts_with($path, '//')
            && !preg_match('/[\s?#]/', $path);
    }

    /**
     * Ziel: Pfad (beginnt mit "/") oder absolute https-URL.
     */
    public static function isValidTarget(string $target): bool
    {
        if ($target === '' || strlen($target) > self::MAX_LENGTH || preg_match('/\s/', $target)) {
            return false;
        }
        if (str_starts_with($target, '/')) {
            return !str_starts_with($target, '//');
        }
        return (bool)preg_match('#^https://[a-z0-9.-]+(:\d+)?([/?\#].*)?$#i', $target);
    }

    /**
     * @return array{rows: list<array{line: int, source_path: string, target_path: string, status_code: int}>, invalid: list<array{line: int, content: string, reason: string}>}
     */
    public static function parseCsv(string $content): array
    {
        $content = (string)preg_replace('/^\xEF\xBB\xBF/', '', $content);
        $rows = [];
        $invalid = [];
        $seen = [];
        $firstMeaningfulLine = true;

        foreach (preg_split('/\r\n|\n|\r/', $content) ?: [] as $index => $raw) {
            $lineNo = $index + 1;
            $line = trim($raw);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $columns = array_map('trim', explode(';', $line));
            if ($firstMeaningfulLine) {
                $firstMeaningfulLine = false;
                if (strtolower($columns[0]) === 'alt') {
                    continue; // Kopfzeile
                }
            }

            if (count($columns) < 2 || count($columns) > 3) {
                $invalid[] = ['line' => $lineNo, 'content' => $line, 'reason' => 'Falsche Spaltenanzahl (erwartet: alt;neu[;status])'];
                continue;
            }

            [$source, $target] = [self::normalizePath($columns[0]), $columns[1]];
            $statusRaw = $columns[2] ?? '';
            $status = self::DEFAULT_STATUS;
            if ($statusRaw !== '') {
                if (!ctype_digit($statusRaw) || !in_array((int)$statusRaw, self::ALLOWED_STATUS_CODES, true)) {
                    $invalid[] = ['line' => $lineNo, 'content' => $line, 'reason' => 'Status muss 301 oder 302 sein'];
                    continue;
                }
                $status = (int)$statusRaw;
            }

            if (!self::isValidSource($source)) {
                $invalid[] = ['line' => $lineNo, 'content' => $line, 'reason' => 'Alter Pfad muss mit "/" beginnen (ohne Leerzeichen, ?, #)'];
                continue;
            }
            if (!self::isValidTarget($target)) {
                $invalid[] = ['line' => $lineNo, 'content' => $line, 'reason' => 'Neues Ziel muss ein Pfad mit "/" oder eine https-URL sein'];
                continue;
            }
            if (isset($seen[$source])) {
                $invalid[] = ['line' => $lineNo, 'content' => $line, 'reason' => 'Alter Pfad kommt in der Datei mehrfach vor'];
                continue;
            }

            $seen[$source] = true;
            $rows[] = ['line' => $lineNo, 'source_path' => $source, 'target_path' => $target, 'status_code' => $status];
        }

        return ['rows' => $rows, 'invalid' => $invalid];
    }

    /**
     * Ziel-Adresse inklusive Query-String der Anfrage.
     */
    public static function buildLocation(string $target, string $query): string
    {
        if ($query === '') {
            return $target;
        }
        return $target . (str_contains($target, '?') ? '&' : '?') . $query;
    }

    /**
     * Sucht den Eintrag zu einem (bereits dekodierten) Anfragepfad. Groß-/Kleinschreibung zählt.
     *
     * @param array<string, array{target_path: string, status_code: int}> $map
     * @return array{target_path: string, status_code: int}|null
     */
    public static function findRedirect(string $path, array $map): ?array
    {
        $normalized = self::normalizePath($path);
        if ($normalized === '' || !isset($map[$normalized])) {
            return null;
        }
        return $map[$normalized];
    }

    /**
     * @return array<string, array{target_path: string, status_code: int}>
     */
    public static function getMap(): array
    {
        $cached = Cache::read(self::CACHE_KEY, self::CACHE_CONFIG);
        if (is_array($cached)) {
            return $cached;
        }

        $map = [];
        try {
            $rows = TableRegistry::getTableLocator()->get('Redirects')
                ->find()
                ->select(['source_path', 'target_path', 'status_code'])
                ->all();
        } catch (DatabaseException) {
            // Tabelle fehlt noch (Migration nicht gelaufen): kein Fallback, keine Cache-Schreibung
            return [];
        }
        foreach ($rows as $row) {
            $map[(string)$row->source_path] = [
                'target_path' => (string)$row->target_path,
                'status_code' => (int)$row->status_code,
            ];
        }
        Cache::write(self::CACHE_KEY, $map, self::CACHE_CONFIG);
        return $map;
    }

    public static function clearCache(): void
    {
        Cache::delete(self::CACHE_KEY, self::CACHE_CONFIG);
    }

    /**
     * Legt Zeilen an bzw. aktualisiert sie (Upsert nach source_path).
     *
     * @param list<array{line: int, source_path: string, target_path: string, status_code: int}> $rows
     * @return array{inserted: int, updated: int, unchanged: int, invalid: list<array{line: int, content: string, reason: string}>}
     */
    public static function import(array $rows, bool $dryRun = false): array
    {
        $table = TableRegistry::getTableLocator()->get('Redirects');
        $result = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'invalid' => []];

        foreach ($rows as $row) {
            $content = $row['source_path'] . ';' . $row['target_path'] . ';' . $row['status_code'];
            $existing = $table->find()->where(['source_path' => $row['source_path']])->first();
            // Die DB-Suche ist nicht case-sensitiv; nur exakte Treffer gelten als Update
            if ($existing !== null && $existing->source_path !== $row['source_path']) {
                $existing = null;
            }

            if ($existing !== null && $existing->target_path === $row['target_path'] && (int)$existing->status_code === $row['status_code']) {
                $result['unchanged']++;
                continue;
            }

            $entity = $existing ?? $table->newEmptyEntity();
            $table->patchEntity($entity, [
                'source_path' => $row['source_path'],
                'target_path' => $row['target_path'],
                'status_code' => $row['status_code'],
            ]);
            if ($entity->hasErrors()) {
                $result['invalid'][] = ['line' => $row['line'], 'content' => $content, 'reason' => implode(' ', array_map(
                    fn ($messages) => implode(' ', array_values((array)$messages)),
                    $entity->getErrors()
                ))];
                continue;
            }
            if (!$dryRun && !$table->save($entity)) {
                $result['invalid'][] = ['line' => $row['line'], 'content' => $content, 'reason' => 'Speichern fehlgeschlagen (Quellpfad bereits vorhanden?)'];
                continue;
            }
            if ($existing === null) {
                $result['inserted']++;
            } else {
                $result['updated']++;
            }
        }

        return $result;
    }

}
