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
use App\Services\ResponsiveImageService as R;
use App\Test\TestCase\AppCakeTestCase;
use Cake\Core\Configure;
use Intervention\Image\Drivers\Imagick\Driver;
use Intervention\Image\ImageManager;

class ImagesRegenerateCommandTest extends AppCakeTestCase
{

    private const IMAGE_ID = 154; // Produkt Milch (Fixture)

    private R $service;

    private string $thumbsPath;

    public function setUp(): void
    {
        parent::setUp();
        Configure::write('app.responsiveImages.originalsDir', TMP . 'tests' . DS . 'image-originals');
        $this->service = new R();
        $this->thumbsPath = $this->service->getThumbsPath(R::TYPE_PRODUCT, self::IMAGE_ID);
        FolderService::nonRecursivelyRemoveAllFiles($this->thumbsPath);
        $this->service->deleteAll(R::TYPE_PRODUCT, self::IMAGE_ID);
        if (!is_dir($this->thumbsPath)) {
            mkdir($this->thumbsPath, 0755, true);
        }
        // altes Bild ohne Original: nur die bisherigen Groessen, groesste 800 x 600
        $manager = new ImageManager(new Driver());
        foreach (['home_default' => 150, 'large_default' => 358, 'thickbox_default' => 800] as $suffix => $width) {
            $manager->createImage($width, (int) ($width * 0.75))->fill('336699')
                ->save($this->thumbsPath . DS . self::IMAGE_ID . '-' . $suffix . '.jpg');
        }
    }

    public function tearDown(): void
    {
        FolderService::nonRecursivelyRemoveAllFiles($this->thumbsPath);
        $this->service->deleteAll(R::TYPE_PRODUCT, self::IMAGE_ID);
        FolderService::rrmdir(TMP . 'tests' . DS . 'image-originals');
        parent::tearDown();
    }

    public function testDryRunChangesNothing(): void
    {
        $this->exec('images_regenerate --type products --id ' . self::IMAGE_ID);
        $this->assertExitSuccess();
        $this->assertOutputContains('Trockenlauf');
        $this->assertOutputContains('products: zu erzeugen 1 ');
        $this->assertSame([], $this->service->getVariantFiles(R::TYPE_PRODUCT, self::IMAGE_ID));
    }

    public function testExecuteCreatesVariantsFromLargestFileWithoutUpscaling(): void
    {
        $this->exec('images_regenerate --type products --id ' . self::IMAGE_ID . ' --execute');
        $this->assertExitSuccess();
        $this->assertOutputContains('products: erzeugt 1 ');

        $variants = $this->service->getVariants(R::TYPE_PRODUCT, self::IMAGE_ID);
        $this->assertSame([200, 400, 800], array_keys($variants['fallback']));
        $this->assertSame([200, 400, 800], array_keys($variants['webp']));
        // bisherige Groessen bleiben, ein Original wird nicht erfunden
        $this->assertFileExists($this->thumbsPath . DS . self::IMAGE_ID . '-home_default.jpg');
        $this->assertNull($this->service->findOriginal(R::TYPE_PRODUCT, self::IMAGE_ID));

        // zweiter Lauf: nichts mehr zu tun
        $this->exec('images_regenerate --type products --id ' . self::IMAGE_ID . ' --execute');
        $this->assertOutputContains('products: erzeugt 0 ');
        $this->assertOutputContains('schon vollstaendig 1');
    }

    public function testOriginalIsUsedWhenAvailable(): void
    {
        $original = TMP . 'regenerate-original.jpg';
        (new ImageManager(new Driver()))->createImage(1700, 1000)->fill('336699')->save($original);
        $this->service->storeOriginal(R::TYPE_PRODUCT, self::IMAGE_ID, $original);
        unlink($original);

        $this->exec('images_regenerate --type products --id ' . self::IMAGE_ID . ' --execute');
        $this->assertExitSuccess();
        $this->assertOutputContains('davon aus Original 1');
        $this->assertSame([200, 400, 800, 1200, 1600, 1700], array_keys($this->service->getVariants(R::TYPE_PRODUCT, self::IMAGE_ID)['webp']));
    }

    public function testUnknownType(): void
    {
        $this->exec('images_regenerate --type sliders');
        $this->assertExitError();
    }

}
