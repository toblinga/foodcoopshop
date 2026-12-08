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

use Admin\Traits\UploadTrait;
use App\Services\FolderService;
use App\Services\ResponsiveImageService as R;
use App\Test\TestCase\AppCakeTestCase;
use Cake\Core\Configure;
use Intervention\Image\Drivers\Imagick\Driver;
use Intervention\Image\ImageManager;

class ResponsiveImageServiceTest extends AppCakeTestCase
{

    private const ID = 987654;

    private R $service;

    private string $originalsDir;

    /** @var array<int, string> */
    private array $tmpFiles = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->originalsDir = TMP . 'tests' . DS . 'image-originals';
        Configure::write('app.responsiveImages.originalsDir', $this->originalsDir);
        $this->service = new R();
        foreach ([R::TYPE_PRODUCT, R::TYPE_BLOG_POST, R::TYPE_MANUFACTURER] as $type) {
            $this->service->deleteAll($type, self::ID);
        }
    }

    public function tearDown(): void
    {
        foreach ([R::TYPE_PRODUCT, R::TYPE_BLOG_POST, R::TYPE_MANUFACTURER] as $type) {
            $this->service->deleteAll($type, self::ID);
        }
        foreach ($this->tmpFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        FolderService::rrmdir($this->originalsDir);
        parent::tearDown();
    }

    private function createImage(int $width, int $height, string $extension = 'jpg'): string
    {
        $file = TMP . 'responsive-test-' . $width . 'x' . $height . '.' . $extension;
        (new ImageManager(new Driver()))->createImage($width, $height)->fill('a64d4d')->save($file);
        $this->tmpFiles[] = $file;
        return $file;
    }

    public function testGenerateVariantsNeverUpscalesAndCreatesWebp(): void
    {
        // Testbild 800 x 600
        $created = $this->service->generateVariants(R::TYPE_BLOG_POST, self::ID, WWW_ROOT . 'img' . DS . 'tests' . DS . 'test-image.jpg');
        $this->assertCount(6, $created);

        $variants = $this->service->getVariants(R::TYPE_BLOG_POST, self::ID);
        $this->assertSame([200, 400, 800], array_keys($variants['fallback']));
        $this->assertSame([200, 400, 800], array_keys($variants['webp']));
        $this->assertSame([400, 300], array_slice(getimagesize($variants['webp'][400]), 0, 2));
        $this->assertSame('image/webp', mime_content_type($variants['webp'][800]));

        $data = $this->service->getSrcsetData(R::TYPE_BLOG_POST, self::ID);
        $this->assertStringContainsString('/files/images/blog_posts/' . self::ID . '-w200.jpg?', $data['srcset']);
        $this->assertStringEndsWith(' 800w', $data['srcset']);
        $this->assertStringContainsString(self::ID . '-w800.webp?', $data['webpSrcset']);
        $this->assertSame(800, $data['largestWidth']);
        $this->assertCount(3, $data['variants']);
    }

    public function testSourceBetweenTwoWidthsGetsVariantInItsOwnWidth(): void
    {
        $this->service->generateVariants(R::TYPE_MANUFACTURER, self::ID, $this->createImage(1000, 500));
        $variants = $this->service->getVariants(R::TYPE_MANUFACTURER, self::ID);
        $this->assertSame([200, 400, 800, 1000], array_keys($variants['fallback']));
        $this->assertTrue($this->service->variantsAreComplete(R::TYPE_MANUFACTURER, self::ID, 1000));
        $this->assertFalse($this->service->variantsAreComplete(R::TYPE_MANUFACTURER, self::ID, 1600));
    }

    public function testProductVariantsUseImageIdPath(): void
    {
        $this->service->generateVariants(R::TYPE_PRODUCT, self::ID, $this->createImage(300, 300, 'png'));
        $data = $this->service->getSrcsetData(R::TYPE_PRODUCT, self::ID);
        $this->assertStringStartsWith('/files/images/products/9/8/7/6/5/4/' . self::ID . '-w200.png?', $data['srcset']);
        $this->assertSame(300, $data['largestWidth']);
    }

    public function testStoreOriginalLimitsLongestEdgeAndIsNotInWebroot(): void
    {
        $original = $this->service->storeOriginal(R::TYPE_PRODUCT, self::ID, $this->createImage(2000, 5000));
        $this->assertNotNull($original);
        $this->assertStringStartsWith($this->originalsDir, $original);
        $this->assertStringNotContainsString(rtrim(WWW_ROOT, DS), $original);
        $this->assertSame([1600, 4000], array_slice(getimagesize($original), 0, 2));
        $this->assertSame($original, $this->service->findOriginal(R::TYPE_PRODUCT, self::ID));

        // neues Original mit anderer Endung ersetzt das alte
        $this->service->storeOriginal(R::TYPE_PRODUCT, self::ID, $this->createImage(500, 400, 'png'));
        $this->assertFileDoesNotExist($original);
        $this->assertStringEndsWith(self::ID . '.png', (string) $this->service->findOriginal(R::TYPE_PRODUCT, self::ID));
    }

    public function testFindBestSourcePrefersOriginalOtherwiseWidestFile(): void
    {
        $thumbsPath = $this->service->getThumbsPath(R::TYPE_BLOG_POST, self::ID);
        $legacySmall = $thumbsPath . DS . self::ID . '-home-default.jpg';
        $legacyLarge = $thumbsPath . DS . self::ID . '-single-default.jpg';
        copy($this->createImage(170, 120), $legacySmall);
        copy($this->createImage(800, 560), $legacyLarge);
        $this->tmpFiles[] = $legacySmall;
        $this->tmpFiles[] = $legacyLarge;

        $source = $this->service->findBestSource(R::TYPE_BLOG_POST, self::ID);
        $this->assertSame($legacyLarge, $source['file']);
        $this->assertFalse($source['isOriginal']);

        $this->service->storeOriginal(R::TYPE_BLOG_POST, self::ID, $this->createImage(1300, 900));
        $source = $this->service->findBestSource(R::TYPE_BLOG_POST, self::ID);
        $this->assertTrue($source['isOriginal']);
        $this->assertSame(1300, $source['width']);
    }

    public function testDeleteVariantsOnlyDeletesVariantsOfThisId(): void
    {
        $this->service->generateVariants(R::TYPE_BLOG_POST, self::ID, $this->createImage(500, 300));
        $thumbsPath = $this->service->getThumbsPath(R::TYPE_BLOG_POST, self::ID);
        $keep = [
            $thumbsPath . DS . self::ID . '-home-default.jpg',
            $thumbsPath . DS . self::ID . '1-w200.jpg', // andere ID
            $thumbsPath . DS . self::ID . '-block.svg',
        ];
        foreach ($keep as $file) {
            file_put_contents($file, 'x');
            $this->tmpFiles[] = $file;
        }
        $this->service->deleteVariants(R::TYPE_BLOG_POST, self::ID);
        $this->assertSame([], $this->service->getVariantFiles(R::TYPE_BLOG_POST, self::ID));
        foreach ($keep as $file) {
            $this->assertFileExists($file);
        }
    }

    public function testDeleteUploadedImageKeepsSvgDrawingsAndDeletesOriginal(): void
    {
        $uploader = new class {
            use UploadTrait;

            public function delete(int $id, string $path, ?string $type): void
            {
                $this->deleteUploadedImage($id, $path, $type);
            }
        };
        $this->service->storeOriginal(R::TYPE_BLOG_POST, self::ID, $this->createImage(500, 300));
        $this->service->generateVariants(R::TYPE_BLOG_POST, self::ID, $this->createImage(500, 300));
        $thumbsPath = $this->service->getThumbsPath(R::TYPE_BLOG_POST, self::ID);
        $svg = $thumbsPath . DS . self::ID . '-block.svg';
        $legacy = $thumbsPath . DS . self::ID . '-home-default.jpg';
        file_put_contents($svg, '<svg/>');
        copy($this->createImage(170, 100), $legacy);
        $this->tmpFiles[] = $svg;

        $uploader->delete(self::ID, $thumbsPath, R::TYPE_BLOG_POST);

        $this->assertFileExists($svg);
        $this->assertFileDoesNotExist($legacy);
        $this->assertSame([], $this->service->getVariantFiles(R::TYPE_BLOG_POST, self::ID));
        $this->assertNull($this->service->findOriginal(R::TYPE_BLOG_POST, self::ID));
    }

    public function testResponsiveImageHtml(): void
    {
        $this->service->generateVariants(R::TYPE_BLOG_POST, self::ID, $this->createImage(900, 600));
        $html = Configure::read('app.htmlHelper');
        $data = $html->getResponsiveImageData(R::TYPE_BLOG_POST, self::ID);

        $lazy = $html->responsiveImage('/a.jpg', $data, ['lazy' => 'lazysizes', 'sizes' => 'auto', 'alt' => 'A & B']);
        $this->assertStringStartsWith('<picture class="responsive-picture"><source type="image/webp" data-srcset="', $lazy);
        $this->assertStringContainsString('class="lazyload" data-src="/a.jpg" data-srcset="', $lazy);
        $this->assertStringContainsString('data-sizes="auto"', $lazy);
        $this->assertStringContainsString('alt="A &amp; B"', $lazy);

        $eager = $html->responsiveImage('/a.jpg', $data, ['sizes' => '(max-width: 767px) 100vw, 300px']);
        $this->assertStringContainsString('<source type="image/webp" srcset="', $eager);
        $this->assertStringContainsString(' sizes="(max-width: 767px) 100vw, 300px"', $eager);
        $this->assertSame(2, substr_count($eager, 'sizes="(max-width: 767px) 100vw, 300px"'));

        // ohne Stufen bleibt es ein einfaches Bild
        $this->assertSame('<img class="x lazyload" data-src="/a.jpg" alt="" />', $html->responsiveImage('/a.jpg', [], ['class' => 'x', 'lazy' => 'lazysizes', 'sizes' => 'auto']));

        $this->assertStringContainsString('data-modal-webp-srcset="', $html->getModalImageSrcsetAttributes($data));
        $this->assertSame('', $html->getModalImageSrcsetAttributes([]));
    }

}
