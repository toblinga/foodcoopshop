<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Weiterleitungen alter Einzelsegment-Adressen (/<slug>/) von lieblingsspeis.at auf die neuen Rezept-/Beitragsadressen.
 * Quelle: config/redirects/root_slugs.csv (Format: alt;neu;status, Kopfzeile wird uebersprungen).
 * INSERT IGNORE: bereits vorhandene Quellpfade bleiben unveraendert, die Migration ist wiederholbar.
 */
class ImportRedirectsRootSlugs extends BaseMigration
{
    private function csvPath(): string
    {
        return __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'redirects' . DIRECTORY_SEPARATOR . 'root_slugs.csv';
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: int}>
     */
    private function rows(): array
    {
        $rows = [];
        $handle = fopen($this->csvPath(), 'r');
        if ($handle === false) {
            throw new \RuntimeException('Root-Slug-CSV nicht gefunden: ' . $this->csvPath());
        }
        $first = true;
        while (($data = fgetcsv($handle, 0, ';', '"', '\\')) !== false) {
            if ($first) {
                $first = false;
                continue;
            }
            if (count($data) < 3 || trim((string)$data[0]) === '') {
                continue;
            }
            $rows[] = [trim($data[0]), trim($data[1]), (int)$data[2]];
        }
        fclose($handle);

        return $rows;
    }

    /**
     * Einfaches MySQL-Quoting fuer Pfade (nur Backslash und Hochkomma muessen escaped werden).
     */
    private function q(string $value): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "''"], $value) . "'";
    }

    public function up(): void
    {
        $now = date('Y-m-d H:i:s');
        foreach ($this->rows() as [$source, $target, $status]) {
            $this->execute(sprintf(
                'INSERT IGNORE INTO fcs_redirects (source_path, target_path, status_code, created, modified) VALUES (%s, %s, %d, %s, %s)',
                $this->q($source),
                $this->q($target),
                $status,
                $this->q($now),
                $this->q($now),
            ));
        }
    }

    public function down(): void
    {
        foreach ($this->rows() as [$source]) {
            $this->execute(sprintf('DELETE FROM fcs_redirects WHERE source_path = %s', $this->q($source)));
        }
    }
}
