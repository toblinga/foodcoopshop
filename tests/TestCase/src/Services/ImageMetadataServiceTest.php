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

use App\Services\FolderService;
use App\Services\ImageMetadataService;
use App\Services\ResponsiveImageService as R;
use App\Test\Fixture\ProductsFixture;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Core\Configure;
use Laminas\Diactoros\UploadedFile;

class ImageMetadataServiceTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    /** @var array<int, string> */
    private array $tmpFiles = [];

    public function setUp(): void
    {
        parent::setUp();
        Configure::write('app.responsiveImages.originalsDir', TMP . 'tests' . DS . 'image-originals');
    }

    public function tearDown(): void
    {
        foreach ($this->tmpFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        FolderService::rrmdir(TMP . 'tests' . DS . 'image-originals');
        parent::tearDown();
    }

    /**
     * JPEG 200 x 100 (links rot, rechts blau) mit EXIF: Ausrichtung 6 (90 Grad im Uhrzeigersinn anzeigen) und GPS-Breite.
     */
    private function createJpegWithGpsExif(string $file): string
    {
        $image = new Imagick();
        $image->newImage(200, 100, new ImagickPixel('blue'));
        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel('red'));
        $draw->rectangle(0, 0, 99, 99);
        $image->drawImage($draw);
        $image->setImageFormat('jpeg');
        $image->setImageCompressionQuality(95);
        $jpeg = $image->getImageBlob();

        // TIFF little endian: IFD0 (Orientation, Zeiger auf GPS-IFD), GPS-IFD (Breite N 48° 12')
        $ifd0 = pack('v', 2)
            . pack('vvVvv', 0x0112, 3, 1, 6, 0)
            . pack('vvVV', 0x8825, 4, 1, 38)
            . pack('V', 0);
        $gps = pack('v', 2)
            . pack('vvV', 0x0001, 2, 2) . "N\0\0\0"
            . pack('vvVV', 0x0002, 5, 3, 68)
            . pack('V', 0)
            . pack('VVVVVV', 48, 1, 12, 1, 0, 1);
        $tiff = "II*\0" . pack('V', 8) . $ifd0 . $gps;
        $app1 = "\xFF\xE1" . pack('n', 2 + 6 + strlen($tiff)) . "Exif\0\0" . $tiff;
        // nach SOI und APP0 (JFIF) einfuegen
        $app0Length = (int) ((array) unpack('n', substr($jpeg, 4, 2)))[1];
        $offset = 4 + $app0Length;
        file_put_contents($file, substr($jpeg, 0, $offset) . $app1 . substr($jpeg, $offset));
        $this->tmpFiles[] = $file;
        return $file;
    }

    /**
     * Minimales ICC-Profil (v2, Matrix/TRC) mit den Primaerfarben von Adobe RGB (1998), Gamma 2.2.
     */
    private function createAdobeRgbIcc(): string
    {
        $s15 = fn (float $v): string => pack('N', (int) round($v * 65536) & 0xFFFFFFFF);
        $xyz = fn (float $x, float $y, float $z): string => 'XYZ ' . "\0\0\0\0" . $s15($x) . $s15($y) . $s15($z);
        $text = 'Adobe RGB test';
        $desc = 'desc' . "\0\0\0\0" . pack('N', strlen($text) + 1) . $text . "\0" . pack('NN', 0, 0) . pack('n', 0) . str_repeat("\0", 1 + 67);
        $curve = 'curv' . "\0\0\0\0" . pack('N', 1) . pack('n', 0x0233) . "\0\0";
        $tags = [
            'desc' => $desc,
            'cprt' => 'text' . "\0\0\0\0" . "no copyright\0",
            'wtpt' => $xyz(0.9642, 1.0, 0.8249),
            'rXYZ' => $xyz(0.60974, 0.31111, 0.01947),
            'gXYZ' => $xyz(0.20528, 0.62567, 0.06087),
            'bXYZ' => $xyz(0.14919, 0.06322, 0.74457),
            'rTRC' => $curve,
            'gTRC' => $curve,
            'bTRC' => $curve,
        ];
        $offset = 128 + 4 + 12 * count($tags);
        $table = pack('N', count($tags));
        $data = '';
        foreach ($tags as $signature => $content) {
            while (strlen($content) % 4 != 0) {
                $content .= "\0";
            }
            $table .= $signature . pack('NN', $offset + strlen($data), strlen($content));
            $data .= $content;
        }
        $size = 128 + strlen($table) + strlen($data);
        $header = pack('N', $size) . 'none' . pack('N', 0x02100000) . 'mntr' . 'RGB ' . 'XYZ '
            . str_repeat("\0", 12) . 'acsp' . 'APPL' . pack('N', 0) . str_repeat("\0", 8) . str_repeat("\0", 8)
            . pack('N', 0) . $s15(0.9642) . $s15(1.0) . $s15(0.8249) . 'none' . str_repeat("\0", 16) . str_repeat("\0", 28);
        return $header . $table . $data;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function exifOf(string $file): array
    {
        return (array) @exif_read_data($file);
    }

    public function testSanitizeRemovesGpsAndAppliesOrientation(): void
    {
        $file = $this->createJpegWithGpsExif(TMP . 'metadata-test.jpg');
        $before = $this->exifOf($file);
        $this->assertSame(6, $before['Orientation']);
        $this->assertSame('N', $before['GPSLatitudeRef']);
        $this->assertTrue(ImageMetadataService::fileHasMetadata($file));

        $this->assertTrue(ImageMetadataService::sanitizeFile($file));

        $after = $this->exifOf($file);
        $this->assertArrayNotHasKey('GPSLatitudeRef', $after);
        $this->assertArrayNotHasKey('GPSLatitude', $after);
        $this->assertArrayNotHasKey('Orientation', $after);
        $this->assertFalse(ImageMetadataService::fileHasMetadata($file));

        // gedreht: hoch statt quer, die linke (rote) Haelfte ist jetzt oben
        $image = new Imagick($file);
        $this->assertSame([100, 200], [$image->getImageWidth(), $image->getImageHeight()]);
        $top = $image->getImagePixelColor(50, 20)->getColor();
        $bottom = $image->getImagePixelColor(50, 180)->getColor();
        $this->assertGreaterThan(200, $top['r']);
        $this->assertLessThan(60, $top['b']);
        $this->assertGreaterThan(200, $bottom['b']);

        // zweiter Lauf: nichts mehr zu tun, Datei bleibt unveraendert
        $hash = md5_file($file);
        $this->assertFalse(ImageMetadataService::sanitizeFile($file));
        $this->assertSame($hash, md5_file($file));
    }

    public function testAdobeRgbIsConvertedToSrgb(): void
    {
        $this->assertNotNull(ImageMetadataService::getSrgbProfilePath(), 'sRGB-Profil fehlt (app.srgbIccProfile)');
        $file = TMP . 'adobe-rgb-test.jpg';
        $this->tmpFiles[] = $file;
        $image = new Imagick();
        $image->newImage(60, 60, new ImagickPixel('rgb(60,180,60)'));
        $image->setImageFormat('jpeg');
        $image->setImageCompressionQuality(100);
        $image->setImageProfile('icc', $this->createAdobeRgbIcc());
        $image->writeImage($file);
        $this->assertNotEmpty((new Imagick($file))->getImageProfiles('icc', false));

        $this->assertTrue(ImageMetadataService::sanitizeFile($file));

        $result = new Imagick($file);
        $this->assertSame([], $result->getImageProfiles('*', false));
        $this->assertSame(Imagick::COLORSPACE_SRGB, $result->getImageColorspace());
        $color = $result->getImagePixelColor(30, 30)->getColor();
        // Adobe-RGB-Gruen ist gesaettigter als sRGB: in sRGB-Werten sinkt Rot deutlich, Gruen bleibt hoch
        $this->assertLessThan(45, $color['r'], 'Farbe nicht nach sRGB umgerechnet: ' . json_encode($color));
        $this->assertGreaterThan(170, $color['g']);
    }

    public function testImageWithoutMetadataIsNotTouched(): void
    {
        $file = TMP . 'clean-test.png';
        $this->tmpFiles[] = $file;
        $image = new Imagick();
        $image->newImage(30, 30, new ImagickPixel('green'));
        $image->setImageFormat('png');
        $image->stripImage();
        $image->writeImage($file);
        $hash = md5_file($file);
        $this->assertFalse(ImageMetadataService::sanitizeFile($file));
        $this->assertSame($hash, md5_file($file));
    }

    public function testUploadRemovesMetadataFromAllFilesIncludingOriginal(): void
    {
        $this->loginAsAdmin();
        $file = $this->createJpegWithGpsExif(WWW_ROOT . 'img' . DS . 'tests' . DS . 'gps-upload.jpg');
        $this->ajaxPost('/admin/tools/doTmpImageUpload', [
            'upload' => new UploadedFile($file, (int) filesize($file), UPLOAD_ERR_OK, 'handyfoto.jpg'),
        ]);
        $tmpFilename = $this->getJsonDecodedResponse()->filename;
        $this->tmpFiles[] = WWW_ROOT . $tmpFilename;
        $this->assertArrayNotHasKey('GPSLatitude', $this->exifOf(WWW_ROOT . $tmpFilename));

        $this->ajaxPost('/admin/products/saveUploadedImageProduct', [
            'objectId' => ProductsFixture::ID_LUNG_STEW,
            'filename' => $tmpFilename,
        ]);
        $this->assertJsonOk();
        $imageId = (int) $this->getJsonDecodedResponse()->imageId;

        $service = new R();
        $files = $service->getVariantFiles(R::TYPE_PRODUCT, $imageId);
        $files[] = (string) $service->findOriginal(R::TYPE_PRODUCT, $imageId);
        $thumbsPath = $service->getThumbsPath(R::TYPE_PRODUCT, $imageId);
        $files[] = $thumbsPath . DS . $imageId . '-thickbox_default.jpg';
        $this->assertCount(4, $files); // Stufe 100 px als JPG und WebP, Original, thickbox
        foreach ($files as $resultFile) {
            $this->assertFileExists($resultFile);
            $this->assertFalse(ImageMetadataService::fileHasMetadata($resultFile), 'Metadaten in ' . basename($resultFile));
            $exif = $this->exifOf($resultFile);
            $this->assertArrayNotHasKey('GPSLatitude', $exif);
            // Ausrichtung angewendet: Hochformat
            $size = getimagesize($resultFile);
            $this->assertNotFalse($size);
            $this->assertGreaterThan($size[0], $size[1], basename($resultFile));
        }

        $this->post('/admin/products/deleteImage/' . ProductsFixture::ID_LUNG_STEW, []);
    }

    public function testCommandCleansOriginalsOnlyWithExecute(): void
    {
        $dir = TMP . 'tests' . DS . 'image-originals' . DS . R::TYPE_BLOG_POST;
        mkdir($dir, 0755, true);
        $original = $this->createJpegWithGpsExif($dir . DS . '987654.jpg');

        $this->exec('images_regenerate --clean-originals');
        $this->assertExitSuccess();
        $this->assertOutputContains('Metadaten, Originale: mit Metadaten 1');
        $this->assertArrayHasKey('GPSLatitude', $this->exifOf($original));

        $this->exec('images_regenerate --clean-originals --execute');
        $this->assertExitSuccess();
        $this->assertOutputContains('Metadaten, Originale: bereinigt 1, Fehler 0');
        $this->assertArrayNotHasKey('GPSLatitude', $this->exifOf($original));
        $this->assertOutputNotContains('products: erzeugt');
    }

}
