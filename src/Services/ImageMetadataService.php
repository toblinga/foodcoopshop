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
use Cake\Log\Log;

/**
 * Entfernt Metadaten aus hochgeladenen Bildern (EXIF inkl. GPS, IPTC, XMP, Kommentare, eingebettete Profile).
 *
 * Reihenfolge: 1. EXIF-Ausrichtung anwenden (das Bild wird gedreht, nicht nur markiert),
 * 2. eingebettetes Farbprofil (z. B. Adobe RGB) nach sRGB umrechnen, CMYK ohne Profil nach sRGB,
 * 3. alle Metadaten und Profile entfernen. Ein Bild ohne Profil gilt als sRGB.
 *
 * Steht Imagick nicht zur Verfuegung, wird nichts veraendert (Rueckgabe false, Eintrag im Log).
 * Fehlt das sRGB-Profil (app.srgbIccProfile), werden Metadaten trotzdem entfernt, die Farben aber nicht umgerechnet.
 *
 * Bewusst ohne CakePHP-Abhaengigkeit im Kern (sanitizeImagick), damit auch der elFinder-Connector es nutzen kann.
 */
class ImageMetadataService
{

    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'jfif', 'png', 'gif', 'webp'];

    public static function isAvailable(): bool
    {
        return extension_loaded('imagick') && class_exists(\Imagick::class);
    }

    public static function getSrgbProfilePath(): ?string
    {
        $path = (string) (Configure::read('app.srgbIccProfile') ?? '');
        return $path !== '' && is_file($path) ? $path : null;
    }

    /**
     * Bereinigt die Datei an Ort und Stelle. Dateien ohne Metadaten und ohne Drehung bleiben unveraendert
     * (kein erneutes Komprimieren).
     *
     * @return bool true, wenn die Datei geaendert wurde
     */
    public static function sanitizeFile(string $file, bool $checkExtension = true): bool
    {
        if (!is_file($file)) {
            return false;
        }
        if ($checkExtension && !in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true)) {
            return false;
        }
        if (!self::isAvailable()) {
            Log::warning('ImageMetadataService: Imagick nicht verfuegbar, Metadaten bleiben in ' . basename($file));
            return false;
        }
        try {
            return self::sanitizeImagickFile($file, self::getSrgbProfilePath());
        } catch (\Throwable $e) {
            Log::error('ImageMetadataService: ' . basename($file) . ': ' . $e->getMessage());
            return false;
        }
    }

    /**
     * @throws \ImagickException
     */
    public static function sanitizeImagickFile(string $file, ?string $srgbProfilePath): bool
    {
        $image = new \Imagick($file);
        if (!self::hasMetadataOrRotation($image)) {
            $image->clear();
            return false;
        }

        $format = strtoupper((string) $image->getImageFormat());
        $quality = (int) $image->getImageCompressionQuality();

        if ($image->getNumberImages() > 1) {
            // Animation (GIF/WebP): Einzelbilder nicht drehen oder umrechnen, nur Metadaten entfernen
            foreach ($image as $frame) {
                $frame->stripImage();
            }
            $image->writeImages($file, true);
            $image->clear();
            return true;
        }

        self::autoOrient($image);
        self::convertToSrgb($image, $srgbProfilePath);
        $image->stripImage();
        if (in_array($format, ['JPEG', 'WEBP'], true)) {
            // Qualitaet der hochgeladenen Datei beibehalten (Imagick liefert 0, wenn unbekannt)
            $image->setImageCompressionQuality($quality > 0 ? max($quality, 85) : 92);
        }
        $image->writeImage($file);
        $image->clear();
        return true;
    }

    public static function hasMetadataOrRotation(\Imagick $image): bool
    {
        if ($image->getImageOrientation() > \Imagick::ORIENTATION_TOPLEFT) {
            return true;
        }
        if ($image->getImageProfiles('*', false) !== []) {
            return true;
        }
        foreach (array_keys($image->getImageProperties('*', true)) as $property) {
            if (preg_match('/^(exif|iptc|xmp|comment|8bim|photoshop|gps)/i', (string) $property)) {
                return true;
            }
        }
        return $image->getImageColorspace() == \Imagick::COLORSPACE_CMYK;
    }

    private static function autoOrient(\Imagick $image): void
    {
        if ($image->getImageOrientation() <= \Imagick::ORIENTATION_TOPLEFT) {
            return;
        }
        $image->autoOrient();
        $image->setImageOrientation(\Imagick::ORIENTATION_TOPLEFT);
    }

    private static function convertToSrgb(\Imagick $image, ?string $srgbProfilePath): void
    {
        $profiles = $image->getImageProfiles('icc', true);
        $isCmyk = $image->getImageColorspace() == \Imagick::COLORSPACE_CMYK;
        if ($srgbProfilePath !== null && (!empty($profiles['icc']) || $isCmyk)) {
            $srgb = (string) file_get_contents($srgbProfilePath);
            if ($isCmyk && empty($profiles['icc'])) {
                // CMYK ohne Profil: einfache Umrechnung, danach als sRGB kennzeichnen
                $image->transformImageColorspace(\Imagick::COLORSPACE_SRGB);
                return;
            }
            // mit lcms: Pixel vom eingebetteten Profil nach sRGB umrechnen
            $image->profileImage('icc', $srgb);
            return;
        }
        if ($isCmyk) {
            $image->transformImageColorspace(\Imagick::COLORSPACE_SRGB);
        }
    }

    /**
     * Alle Bilddateien unterhalb von $dir (rekursiv).
     *
     * @return \Generator<int, string>
     */
    public static function findImageFiles(string $dir): \Generator
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile() && in_array(strtolower($file->getExtension()), self::IMAGE_EXTENSIONS, true)) {
                yield $file->getPathname();
            }
        }
    }

    /**
     * Fuer den Trockenlauf: hat die Datei Metadaten oder eine EXIF-Drehung?
     */
    public static function fileHasMetadata(string $file): bool
    {
        if (!self::isAvailable()) {
            return false;
        }
        try {
            $image = new \Imagick();
            $image->pingImage($file);
            $result = self::hasMetadataOrRotation($image);
            $image->clear();
            return $result;
        } catch (\Throwable $e) {
            return false;
        }
    }

}
