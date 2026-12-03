<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Nachtrag zu den Weiterleitungen alter WordPress-Seitenadressen auf Root-Ebene
 * (z. B. /virtuellekundenkarte/). Quelle: config/redirects/root_slugs_nachtrag.csv.
 * Bereits vorhandene Quell-Pfade werden nicht ueberschrieben (INSERT IGNORE).
 */
class ImportRedirectsRootSlugsNachtrag extends BaseMigration
{
    private function csvPath(): string
    {
        return __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'redirects' . DIRECTORY_SEPARATOR . 'root_slugs_nachtrag.csv';
    }

    /**
     * @return list<array{0: string, 1: string, 2: int}>
     */
    private function rows(): array
    {
        $rows = [];
        $handle = fopen($this->csvPath(), 'r');
        if ($handle === false) {
            throw new \RuntimeException('CSV nicht gefunden: ' . $this->csvPath());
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
            $rows[] = [trim((string)$data[0]), trim((string)$data[1]), (int)$data[2]];
        }
        fclose($handle);

        return $rows;
    }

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
            $this->execute('DELETE FROM fcs_redirects WHERE source_path = ' . $this->q($source));
        }
    }
}
