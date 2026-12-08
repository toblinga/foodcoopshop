<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
namespace App\Command;

use App\Services\ImageMetadataService;
use App\Services\ResponsiveImageService;
use Cake\Core\Configure;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\ORM\TableRegistry;

/**
 * Erzeugt die hochaufloesenden Stufen (app.responsiveImages) fuer vorhandene Bilder nach.
 * Quelle ist das geschuetzte Original, bei alten Bildern ohne Original die breiteste vorhandene Datei;
 * es wird nie hochskaliert. Ohne --execute nur Trockenlauf.
 *
 *   bin/cake images_regenerate                      Trockenlauf, alle Bildarten
 *   bin/cake images_regenerate --execute            Stufen erzeugen, wo sie fehlen oder unvollstaendig sind
 *   bin/cake images_regenerate --execute --force    alle neu erzeugen (z. B. nach Aenderung der Breiten/Qualitaet)
 *   bin/cake images_regenerate --type products --id 123 --execute
 *   bin/cake images_regenerate --clean-public --execute     Metadaten aus allen oeffentlichen Bildern entfernen
 *   bin/cake images_regenerate --clean-originals --execute  Metadaten aus den geschuetzten Originalen entfernen
 *
 * --force bereinigt zusaetzlich die oeffentlichen Bilder (wie --clean-public). Die Originale werden nur mit
 * --clean-originals angefasst. --clean-public/--clean-originals ohne --force erzeugen keine Stufen. Bereinigt wird nur, wo Metadaten oder eine EXIF-Drehung vorhanden sind.
 */
class ImagesRegenerateCommand extends Command
{

    private const ID_SOURCES = [
        ResponsiveImageService::TYPE_PRODUCT => ['Images', 'id_image'],
        ResponsiveImageService::TYPE_BLOG_POST => ['BlogPosts', 'id_blog_post'],
        ResponsiveImageService::TYPE_MANUFACTURER => ['Manufacturers', 'id_manufacturer'],
        ResponsiveImageService::TYPE_CATEGORY => ['Categories', 'id_category'],
    ];

    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return $parser
            ->setDescription('Erzeugt die hochaufloesenden Bildstufen (inkl. WebP) fuer vorhandene Bilder nach. Ohne --execute nur Trockenlauf.')
            ->addOption('execute', ['boolean' => true, 'help' => 'Stufen wirklich erzeugen (sonst Trockenlauf)'])
            ->addOption('force', ['boolean' => true, 'help' => 'auch vollstaendige Bilder neu erzeugen'])
            ->addOption('type', ['help' => 'nur eine Bildart: ' . join(', ', array_keys(self::ID_SOURCES))])
            ->addOption('id', ['help' => 'nur diese ID (Bild-ID bei Produkten), nur zusammen mit --type'])
            ->addOption('clean-public', ['boolean' => true, 'help' => 'Metadaten (EXIF/GPS, IPTC, XMP, Kommentare) aus allen oeffentlichen Bildern unter webroot/files und den Mitgliederfotos entfernen'])
            ->addOption('clean-originals', ['boolean' => true, 'help' => 'Metadaten aus den geschuetzten Originalen (files_private/image-originals) entfernen']);
    }

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $service = new ResponsiveImageService();
        $execute = (bool) $args->getOption('execute');
        $force = (bool) $args->getOption('force');
        $onlyType = $args->getOption('type');
        $onlyId = $args->getOption('id');

        if ($onlyType !== null && !isset(self::ID_SOURCES[$onlyType])) {
            $io->error('Unbekannte Bildart: ' . $onlyType);
            return static::CODE_ERROR;
        }
        if ($onlyId !== null && $onlyType === null) {
            $io->error('--id nur zusammen mit --type');
            return static::CODE_ERROR;
        }

        $io->out($execute ? 'Stufen werden erzeugt.' : 'Trockenlauf (nichts wird geaendert, mit --execute ausfuehren).');
        $io->out('Breiten: ' . join(', ', array_keys($service->getWidths())) . ' (je Originalformat + WebP, nie hochskaliert)');

        $totals = ['todo' => 0, 'complete' => 0, 'noSource' => 0, 'errors' => 0, 'bytes' => 0];
        // nur Bereinigen (--clean-public/--clean-originals ohne --force): keine Stufen erzeugen
        $onlyClean = !$force && ((bool) $args->getOption('clean-public') || (bool) $args->getOption('clean-originals'));
        foreach (self::ID_SOURCES as $type => [$tableName, $idField]) {
            if ($onlyClean) {
                break;
            }
            if ($onlyType !== null && $type != $onlyType) {
                continue;
            }
            if (!$service->isEnabled($type)) {
                $io->out($type . ': nicht aktiviert (app.responsiveImages.types)');
                continue;
            }
            $query = TableRegistry::getTableLocator()->get($tableName)->find()->select([$idField])->orderBy([$idField => 'ASC']);
            if ($onlyId !== null) {
                $query->where([$idField => (int) $onlyId]);
            }

            $counts = ['todo' => 0, 'fromOriginal' => 0, 'complete' => 0, 'noSource' => 0, 'errors' => 0, 'bytes' => 0];
            foreach ($query->all() as $entity) {
                $id = (int) $entity->get($idField);
                $source = $service->findBestSource($type, $id);
                if ($source === null) {
                    $counts['noSource']++;
                    continue;
                }
                if (!$force && $service->variantsAreComplete($type, $id, $source['width'])) {
                    $counts['complete']++;
                    continue;
                }
                $counts['todo']++;
                if ($source['isOriginal']) {
                    $counts['fromOriginal']++;
                }
                $label = $type . ' ' . $id . ': Quelle ' . basename($source['file']) . ' (' . $source['width'] . ' px'
                    . ($source['isOriginal'] ? ', Original' : ', kein Original') . ')';
                if (!$execute) {
                    $io->verbose($label . ' -> Breiten ' . join(', ', array_keys($service->getTargetWidths($source['width']))));
                    continue;
                }
                try {
                    // Quelle kann selbst eine Stufe sein, die beim Neuerzeugen geloescht wird: vorher kopieren
                    $sourceFile = $source['file'];
                    if (!$source['isOriginal']) {
                        $sourceFile = TMP . 'images_regenerate_' . $type . '_' . $id . '.' . pathinfo($source['file'], PATHINFO_EXTENSION);
                        copy($source['file'], $sourceFile);
                    }
                    try {
                        $created = $service->generateVariants($type, $id, $sourceFile);
                    } finally {
                        if ($sourceFile !== $source['file'] && is_file($sourceFile)) {
                            unlink($sourceFile);
                        }
                    }
                    foreach ($created as $file) {
                        $counts['bytes'] += (int) filesize($file);
                    }
                    $io->verbose($label . ' -> ' . count($created) . ' Dateien');
                } catch (\Throwable $e) {
                    $counts['errors']++;
                    $io->err($label . ': ' . $e->getMessage());
                }
            }

            $line = $type . ': ' . ($execute ? 'erzeugt ' : 'zu erzeugen ') . $counts['todo']
                . ' (davon aus Original ' . $counts['fromOriginal'] . ', sonst aus der groessten vorhandenen Datei)'
                . ', schon vollstaendig ' . $counts['complete']
                . ', ohne Bild ' . $counts['noSource'];
            if ($execute) {
                $line .= ', Fehler ' . $counts['errors'] . ', neu geschrieben ' . $this->formatBytes($counts['bytes']);
            }
            $io->out($line);
            foreach (['todo', 'complete', 'noSource', 'errors', 'bytes'] as $key) {
                $totals[$key] += $counts[$key];
            }
        }

        $cleanPublic = $force || (bool) $args->getOption('clean-public');
        $cleanOriginals = (bool) $args->getOption('clean-originals');
        if ($cleanPublic || $cleanOriginals) {
            if (!ImageMetadataService::isAvailable()) {
                $io->warning('Imagick nicht verfuegbar: Metadaten koennen nicht entfernt werden.');
            } else {
                if ($cleanPublic) {
                    $dirs = [rtrim(WWW_ROOT, DS) . DS . 'files', (string) Configure::read('app.customerImagesDir')];
                    $totals['errors'] += $this->cleanMetadata($io, 'oeffentliche Bilder', $dirs, $execute);
                }
                if ($cleanOriginals) {
                    $dirs = [(string) Configure::read('app.responsiveImages.originalsDir')];
                    $totals['errors'] += $this->cleanMetadata($io, 'Originale', $dirs, $execute);
                }
            }
        }

        $io->out('Gesamt: ' . ($execute ? 'erzeugt ' : 'zu erzeugen ') . $totals['todo'] . ', vollstaendig ' . $totals['complete']
            . ($execute ? ', Fehler ' . $totals['errors'] . ', ' . $this->formatBytes($totals['bytes']) : ''));
        if ($execute && $totals['todo'] > 0) {
            $io->out('Danach den Cache leeren (bin/cake cache clear_all), damit die Produktlisten das srcset ausliefern.');
        }

        return $totals['errors'] > 0 ? static::CODE_ERROR : static::CODE_SUCCESS;
    }

    /**
     * @param array<int, string> $dirs
     * @return int Anzahl Fehler
     */
    private function cleanMetadata(ConsoleIo $io, string $label, array $dirs, bool $execute): int
    {
        $found = 0;
        $cleaned = 0;
        $errors = 0;
        foreach ($dirs as $dir) {
            foreach (ImageMetadataService::findImageFiles($dir) as $file) {
                if (!ImageMetadataService::fileHasMetadata($file)) {
                    continue;
                }
                $found++;
                if (!$execute) {
                    $io->verbose('Metadaten: ' . $file);
                    continue;
                }
                if (ImageMetadataService::sanitizeFile($file)) {
                    $cleaned++;
                    $io->verbose('bereinigt: ' . $file);
                } else {
                    $errors++;
                    $io->err('nicht bereinigt: ' . $file);
                }
            }
        }
        $io->out('Metadaten, ' . $label . ': ' . ($execute ? 'bereinigt ' . $cleaned . ', Fehler ' . $errors : 'mit Metadaten ' . $found . ' (mit --execute bereinigen)'));
        return $errors;
    }

    private function formatBytes(int $bytes): string
    {
        return number_format($bytes / 1024 / 1024, 1, ',', '.') . ' MB';
    }

}
