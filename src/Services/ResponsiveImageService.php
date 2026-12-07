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
namespace App\Services;

use Cake\Core\Configure;
use Intervention\Image\Drivers\Imagick\Driver;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;

/**
 * Hochaufloesende Bilder (Fork): beim Upload bleibt das Original (geschuetzt in files_private) erhalten,
 * daraus entsteht eine Breitenstaffel (app.responsiveImages.widths) jeweils im Originalformat und als WebP.
 *
 * Dateinamen der Stufen: "<id>-w<echte Breite>.<ext>" neben den bisherigen Groessen (z. B. "12-w800.jpg",
 * "12-w800.webp"). Die echte Breite steht im Namen, damit das srcset ohne getimagesize() auskommt; kleinere
 * Bilder werden nie hochskaliert. Die bisherigen Dateien (-home_default usw.) bleiben unveraendert.
 */
class ResponsiveImageService
{

    public const TYPE_PRODUCT = 'products';
    public const TYPE_BLOG_POST = 'blog_posts';
    public const TYPE_MANUFACTURER = 'manufacturers';
    public const TYPE_CATEGORY = 'categories';

    /**
     * bisherige Groessen je Bildart, dienen beim Nachgenerieren als Quelle, wenn es kein Original gibt
     */
    private const LEGACY_SIZE_CONFIG = [
        self::TYPE_PRODUCT => 'app.productImageSizes',
        self::TYPE_BLOG_POST => 'app.blogPostImageSizes',
        self::TYPE_MANUFACTURER => 'app.manufacturerImageSizes',
        self::TYPE_CATEGORY => 'app.categoryImageSizes',
    ];

    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'jfif', 'png', 'gif', 'webp'];

    public function isEnabled(string $type): bool
    {
        return in_array($type, (array) Configure::read('app.responsiveImages.types'), true);
    }

    /**
     * @return array<int, array{quality?: int, webpQuality?: int}> Breite => Optionen, aufsteigend sortiert
     */
    public function getWidths(): array
    {
        $widths = [];
        foreach ((array) Configure::read('app.responsiveImages.widths') as $width => $options) {
            $widths[(int) $width] = (array) $options;
        }
        ksort($widths);
        return $widths;
    }

    public function getOriginalMaxEdge(): int
    {
        return (int) (Configure::read('app.responsiveImages.originalMaxEdge') ?? 4000);
    }

    public function getThumbsPath(string $type, int $id): string
    {
        $htmlHelper = Configure::read('app.htmlHelper');
        if ($type == self::TYPE_PRODUCT) {
            return $htmlHelper->getProductThumbsPath($htmlHelper->getProductImageIdAsPath($id));
        }
        return $htmlHelper->getUploadImageDir() . DS . $type;
    }

    public function getUrlPrefix(string $type, int $id): string
    {
        $prefix = Configure::read('app.uploadedImagesDir') . DS . $type . DS;
        if ($type == self::TYPE_PRODUCT) {
            $prefix .= Configure::read('app.htmlHelper')->getProductImageIdAsPath($id) . DS;
        }
        return str_replace(DS, '/', $prefix);
    }

    public function getOriginalsDir(string $type): string
    {
        return rtrim((string) Configure::read('app.responsiveImages.originalsDir'), DS . '/') . DS . $type;
    }

    public function findOriginal(string $type, int $id): ?string
    {
        foreach ($this->globIdFiles($this->getOriginalsDir($type), $id . '.') as $file) {
            if (preg_match('/^' . $id . '\.(' . join('|', self::IMAGE_EXTENSIONS) . ')$/i', basename($file))) {
                return $file;
            }
        }
        return null;
    }

    /**
     * Legt das hochgeladene Bild als Original ab (laengste Kante hoechstens originalMaxEdge, sonst unveraendert).
     * Ein frueheres Original derselben ID (auch mit anderer Endung) wird ersetzt.
     */
    public function storeOriginal(string $type, int $id, string $sourceFile): ?string
    {
        if (!is_file($sourceFile)) {
            return null;
        }
        $extension = $this->getExtension($sourceFile);
        if ($extension === null) {
            return null;
        }
        $this->deleteOriginal($type, $id);
        $dir = $this->getOriginalsDir($type);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $target = $dir . DS . $id . '.' . (in_array($extension, ['jpeg', 'jfif'], true) ? 'jpg' : $extension);

        $info = @getimagesize($sourceFile);
        $maxEdge = $this->getOriginalMaxEdge();
        $isJpeg = in_array($extension, ['jpg', 'jpeg', 'jfif'], true);
        // JPEG: die Upload-Zwischendatei ist mit Qualitaet 100 gespeichert, als Original reicht 92 (etwa ein Drittel der Groesse)
        if ($isJpeg || ($info !== false && max($info[0], $info[1]) > $maxEdge)) {
            $this->getManager(false)->decodePath($sourceFile)
                ->scaleDown($maxEdge, $maxEdge)
                ->save($target, quality: 92);
        } else {
            copy($sourceFile, $target);
        }
        // Original ebenfalls ohne Metadaten (Upload ist schon bereinigt, das hier greift z. B. bei Altbestand)
        ImageMetadataService::sanitizeFile($target);
        return $target;
    }

    public function deleteOriginal(string $type, int $id): void
    {
        $original = $this->findOriginal($type, $id);
        while ($original !== null) {
            unlink($original);
            $original = $this->findOriginal($type, $id);
        }
    }

    /**
     * Erzeugt alle Stufen aus $sourceFile neu (alte Stufen derselben ID werden vorher entfernt).
     * Breiten groesser als das Quellbild entfallen; ist das Quellbild breiter als die letzte erzeugte
     * Stufe, aber schmaler als die naechste, entsteht zusaetzlich eine Stufe in Originalbreite.
     *
     * @return array<int, string> erzeugte Dateien
     */
    public function generateVariants(string $type, int $id, string $sourceFile): array
    {
        $extension = $this->getExtension($sourceFile);
        if ($extension === null) {
            return [];
        }
        if (in_array($extension, ['jpeg', 'jfif'], true)) {
            $extension = 'jpg';
        }

        // Quelle mit Metadaten (z. B. alte Datei): erst bereinigen, damit Ausrichtung und Farbprofil stimmen
        $cleanCopy = null;
        if (ImageMetadataService::fileHasMetadata($sourceFile)) {
            $cleanCopy = TMP . 'responsive_' . uniqid() . '.' . $extension;
            copy($sourceFile, $cleanCopy);
            ImageMetadataService::sanitizeFile($cleanCopy);
            $sourceFile = $cleanCopy;
        }
        try {
            $source = $this->getManager(true)->decodePath($sourceFile);
        } finally {
            if ($cleanCopy !== null && is_file($cleanCopy)) {
                unlink($cleanCopy);
            }
        }
        $sourceWidth = $source->width();

        $this->deleteVariants($type, $id);
        $thumbsPath = $this->getThumbsPath($type, $id);
        if (!is_dir($thumbsPath)) {
            mkdir($thumbsPath, 0755, true);
        }

        $created = [];
        foreach ($this->getTargetWidths($sourceWidth) as $width => $options) {
            $image = clone $source;
            if ($width < $sourceWidth) {
                $image->scaleDown(width: $width);
            }
            $realWidth = $image->width();
            $baseName = $thumbsPath . DS . $id . '-w' . $realWidth;
            if ($extension != 'webp') {
                $this->saveFallback($image, $baseName . '.' . $extension, (int) ($options['quality'] ?? 82));
                $created[] = $baseName . '.' . $extension;
            }
            $image->encode(new WebpEncoder(quality: (int) ($options['webpQuality'] ?? 80)))->save($baseName . '.webp');
            $created[] = $baseName . '.webp';
        }
        return $created;
    }

    /**
     * Zielbreiten fuer ein Quellbild: nie hochskalieren.
     *
     * @return array<int, array{quality?: int, webpQuality?: int}>
     */
    public function getTargetWidths(int $sourceWidth): array
    {
        $result = [];
        foreach ($this->getWidths() as $width => $options) {
            if ($width <= $sourceWidth) {
                $result[$width] = $options;
                continue;
            }
            // naechstgroessere Stufe gibt es nicht im Quellbild: Stufe in Originalbreite mit deren Qualitaet
            if (!isset($result[$sourceWidth]) && $sourceWidth > 0) {
                $result[$sourceWidth] = $options;
            }
            break;
        }
        return $result;
    }

    /**
     * Entfernt nur die Stufen dieser ID ("<id>-w<zahl>.<bildendung>"), keine anderen Dateien im Ordner.
     */
    public function deleteVariants(string $type, int $id): void
    {
        foreach ($this->getVariantFiles($type, $id) as $file) {
            unlink($file);
        }
    }

    public function deleteAll(string $type, int $id): void
    {
        $this->deleteVariants($type, $id);
        $this->deleteOriginal($type, $id);
    }

    /**
     * @return array<int, string>
     */
    public function getVariantFiles(string $type, int $id): array
    {
        $result = [];
        foreach ($this->globIdFiles($this->getThumbsPath($type, $id), $id . '-w') as $file) {
            if (preg_match('/^' . $id . '-w\d+\.(' . join('|', self::IMAGE_EXTENSIONS) . ')$/i', basename($file))) {
                $result[] = $file;
            }
        }
        return $result;
    }

    /**
     * Vorhandene Stufen einer ID, nach Breite sortiert.
     *
     * @return array{fallback: array<int, string>, webp: array<int, string>} Breite => Dateipfad
     */
    public function getVariants(string $type, int $id): array
    {
        $result = ['fallback' => [], 'webp' => []];
        if ($id <= 0 || !$this->isEnabled($type)) {
            return $result;
        }
        foreach ($this->getVariantFiles($type, $id) as $file) {
            if (!preg_match('/-w(\d+)\.([a-z]+)$/i', basename($file), $matches)) {
                continue;
            }
            $key = strtolower($matches[2]) == 'webp' ? 'webp' : 'fallback';
            $result[$key][(int) $matches[1]] = $file;
        }
        ksort($result['fallback']);
        ksort($result['webp']);
        // WebP-Quellen (z. B. hochgeladene WebP-Datei) dienen auch als Fallback
        if (empty($result['fallback'])) {
            $result['fallback'] = $result['webp'];
        }
        return $result;
    }

    /**
     * srcset-Daten fuer Templates und API. Leeres Array, wenn keine Stufen vorhanden sind.
     *
     * Schluessel: srcset, webpSrcset, largestSrc, largestWidth, variants (Liste von width/src/webp)
     *
     * @return array<string, mixed>
     */
    public function getSrcsetData(string $type, int $id): array
    {
        $variants = $this->getVariants($type, $id);
        if (empty($variants['fallback'])) {
            return [];
        }
        $urlPrefix = $this->getUrlPrefix($type, $id);
        $toUrl = fn (string $file): string => $urlPrefix . basename($file) . '?' . filemtime($file);

        $srcset = [];
        $webpSrcset = [];
        $list = [];
        foreach ($variants['fallback'] as $width => $file) {
            $src = $toUrl($file);
            $srcset[] = $src . ' ' . $width . 'w';
            $webp = isset($variants['webp'][$width]) ? $toUrl($variants['webp'][$width]) : null;
            if ($webp !== null) {
                $webpSrcset[] = $webp . ' ' . $width . 'w';
            }
            $list[] = ['width' => $width, 'src' => $src, 'webp' => $webp];
        }
        $largestWidth = (int) array_key_last($variants['fallback']);

        return [
            'srcset' => join(', ', $srcset),
            // nur vollstaendig nutzbar, wenn jede Stufe auch als WebP vorliegt
            'webpSrcset' => count($webpSrcset) == count($srcset) ? join(', ', $webpSrcset) : '',
            'largestSrc' => $toUrl($variants['fallback'][$largestWidth]),
            'largestWidth' => $largestWidth,
            'variants' => $list,
        ];
    }

    /**
     * Beste vorhandene Quelle zum Nachgenerieren: Original, sonst die breiteste vorhandene Datei
     * (Stufen oder bisherige Groessen).
     *
     * @return array{file: string, width: int, isOriginal: bool}|null
     */
    public function findBestSource(string $type, int $id): ?array
    {
        $original = $this->findOriginal($type, $id);
        if ($original !== null) {
            $info = @getimagesize($original);
            if ($info !== false) {
                return ['file' => $original, 'width' => (int) $info[0], 'isOriginal' => true];
            }
        }

        $candidates = $this->getVariantFiles($type, $id);
        $thumbsPath = $this->getThumbsPath($type, $id);
        foreach ((array) Configure::read(self::LEGACY_SIZE_CONFIG[$type] ?? '') as $options) {
            foreach ($this->globIdFiles($thumbsPath, $id . $options['suffix'] . '.') as $file) {
                $candidates[] = $file;
            }
        }

        $best = null;
        foreach ($candidates as $file) {
            if ($this->getExtension($file) === null) {
                continue;
            }
            $info = @getimagesize($file);
            if ($info === false) {
                continue;
            }
            $width = (int) $info[0];
            // bei gleicher Breite das Nicht-WebP bevorzugen (meist hoehere Qualitaet)
            if ($best === null || $width > $best['width']
                || ($width == $best['width'] && str_ends_with($best['file'], '.webp') && !str_ends_with($file, '.webp'))) {
                $best = ['file' => $file, 'width' => $width, 'isOriginal' => false];
            }
        }
        return $best;
    }

    /**
     * Stimmen die vorhandenen Stufen mit dem ueberein, was aus einer Quelle dieser Breite entstehen wuerde?
     */
    public function variantsAreComplete(string $type, int $id, int $sourceWidth): bool
    {
        $variants = $this->getVariants($type, $id);
        $expected = array_keys($this->getTargetWidths($sourceWidth));
        sort($expected);
        return array_keys($variants['webp']) == $expected && array_keys($variants['fallback']) == $expected;
    }

    /**
     * Upload (Admin): Original ablegen und Stufen daraus erzeugen. Fehler werden protokolliert und
     * brechen den Upload nicht ab, die bisherigen Groessen sind dann trotzdem vorhanden.
     */
    public function processUpload(string $type, int $id, string $uploadedFile): void
    {
        if (!$this->isEnabled($type)) {
            return;
        }
        try {
            $original = $this->storeOriginal($type, $id, $uploadedFile);
            if ($original !== null) {
                $this->generateVariants($type, $id, $original);
            }
        } catch (\Throwable $e) {
            \Cake\Log\Log::error('ResponsiveImageService: ' . $type . ' ' . $id . ': ' . $e->getMessage());
        }
    }

    private function saveFallback(ImageInterface $image, string $filename, int $quality): void
    {
        $image->save($filename, quality: $quality);
    }

    private function getManager(bool $strip): ImageManager
    {
        // strip: Metadaten (z. B. GPS) nicht in die oeffentlichen Stufen uebernehmen
        return new ImageManager(new Driver(), strip: $strip);
    }

    private function getExtension(string $file): ?string
    {
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        return in_array($extension, self::IMAGE_EXTENSIONS, true) ? $extension : null;
    }

    /**
     * @return array<int, string>
     */
    private function globIdFiles(string $dir, string $prefix): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $files = glob($dir . DS . $prefix . '*');
        return $files === false ? [] : $files;
    }

}
